<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Frontend;

use Closure;
use FChubCustomerPortal\Domain\Data\PortalDataError;
use FChubCustomerPortal\Domain\{PortalContext, PortalRoute, PortalUrls, RouteContext, View};
use FChubCustomerPortal\FluentCart\{AdmissionState, EmbeddedPortal, PortalApi, PortalFormatting, PortalForms, PortalGate};
use FChubCustomerPortal\Navigation\NavItems;
use FChubCustomerPortal\Views\{
    Display, DownloadsView, Frame, LicensesView, MessageView, OrdersView, OrderView, ProfileView, SubscriptionsView, SubscriptionView
};

defined('ABSPATH') || exit;

/** Admits the member before selecting one read-only view and its data. */
final readonly class PortalRenderer
{
    public function __construct(private PortalGate $gate, private PortalApi $api)
    {
    }

    /**
     * @param array<string, mixed> $attributes
     * @param string|Closure(PortalContext, PortalApi): string $content
     */
    public function render(array $attributes, string|Closure $content, string $wrapperAttributes): string
    {
        $location = $this->gate->location();
        if (!$location->isProfilePage) {
            return '';
        }
        if ($this->gate->incompatibility() !== null) {
            return $this->gate->stockDashboard();
        }
        $admission = $this->gate->admit();
        if ($admission->state !== AdmissionState::Admitted) {
            return Frame::notice($admission->html, $wrapperAttributes);
        }
        $context = $this->gate->context($location);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Pure routing validates only the prefixed query values; unslashing preserves search text.
        $query = wp_unslash($_GET);
        $route = PortalRoute::resolve($location->relativePath, $query, $context->routing);
        $activeTab = '';
        try {
            if ($route->view === View::FluentCart || trim($location->relativePath, '/') === 'profile') {
                $routing = new RouteContext(
                    $context->routing->licensesEnabled,
                    $context->routing->reviewsEnabled,
                    $this->api->hasProfileSections(),
                    $context->routing->customEndpoints,
                );
                $context = new PortalContext($location, $context->customer, $routing);
                $route = PortalRoute::resolve($location->relativePath, $query, $routing);
            }
            if ($route->view === View::FluentCart) {
                $body = (new EmbeddedPortal())->render($context);
            } elseif ($route->view === View::Custom) {
                $custom = $this->gate->customContent();
                $body = $custom->html;
                $activeTab = $custom->activeTab;
            } else {
                $body = $this->body($context, $route, $content);
            }
        } catch (PortalDataError) {
            $body = MessageView::error();
        }
        $sections = is_array($attributes['sections'] ?? null) ? $attributes['sections'] : [];
        $items = (new NavItems($this->gate))->forCustomer($context, $sections);
        $wrapperAttributes = Interactivity::region($wrapperAttributes, $context, $route);
        return Frame::render($context, $route, $items, $body, $admission->html, $wrapperAttributes, $attributes, $activeTab);
    }

    /** @param string|Closure(PortalContext, PortalApi): string $content */
    private function body(PortalContext $context, PortalRoute $route, string|Closure $content): string
    {
        $urls = new PortalUrls($context->location->baseUrl);
        $display = new Display(new PortalFormatting());
        $shop = $context->location->shopUrl;
        return match ($route->view) {
            View::Home => $content instanceof Closure ? $content($context, $this->api) : $content,
            View::Orders => (new OrdersView($display, $urls, $shop))->render($this->api->orders($route->page, $route->search), $route->search),
            View::Order => ($order = $this->api->order($route->id)) === null ? MessageView::notFound() : (new OrderView($display, $urls))->render($order),
            View::Subscriptions => (new SubscriptionsView($display, $urls, $shop))->render($this->api->subscriptions($route->page)),
            View::Subscription => ($subscription = $this->api->subscription($route->id)) === null
                ? MessageView::notFound() : (new SubscriptionView($display, $urls))->render($subscription),
            View::Downloads => (new DownloadsView($urls, $shop))->render($this->api->downloads($route->page)),
            View::Licenses => (new LicensesView($display, $urls, $shop))->render($this->api->licenses($route->page)),
            View::Profile => (new ProfileView(new PortalForms()))->render($this->api->profile()),
            default => MessageView::notFound(),
        };
    }
}
