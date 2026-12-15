<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Domain\PortalRoute;
use FChubCustomerPortal\Domain\View;
use FChubCustomerPortal\Navigation\NavItem;

defined('ABSPATH') || exit;

/** Composes trusted rendered content inside an escaped account frame. */
final readonly class Frame
{
    /**
     * @param list<NavItem> $items
     * @param array<string, mixed> $attributes
     */
    public static function render(
        PortalContext $context,
        PortalRoute $route,
        array $items,
        string $body,
        string $noticeHtml,
        string $wrapperAttributes,
        array $attributes,
        string $activeTab = '',
    ): string {
        $customer = $context->customer;
        $avatar = esc_url($customer->avatarUrl);
        $navigation = ($attributes['navigation'] ?? '') === 'tabs' ? 'tabs' : 'sidebar';
        $density = ($attributes['density'] ?? '') === 'compact' ? 'compact' : 'comfortable';
        $html = '<section ' . $wrapperAttributes . ' aria-label="' . esc_attr__('Customer account', 'fchub-customer-portal') . '">';
        $html .= '<header class="fcp-header">';
        if ($avatar !== '') {
            $html .= '<img class="fcp-avatar" src="' . $avatar . '" alt="" width="56" height="56">';
        }
        $html .= '<div class="fcp-identity"><h2 class="fcp-customer-name">' . esc_html($customer->name) . '</h2>';
        $html .= '<p class="fcp-muted">' . esc_html($customer->email) . '</p></div>';
        $html .= '<a class="fcp-logout" href="' . esc_url(wp_logout_url(home_url())) . '">'
            . esc_html__('Log out', 'fchub-customer-portal') . '</a></header>';
        $html .= '<div class="fcp-layout" data-navigation="' . $navigation . '" data-density="' . $density . '">';
        $html .= '<nav class="fcp-navigation" aria-label="' . esc_attr__('Account navigation', 'fchub-customer-portal') . '"><ul>';
        $active = $route->view === View::Custom && $activeTab !== '' ? $activeTab : self::activeKey($context, $route);
        $owned = !in_array($route->view, [View::Custom, View::FluentCart], true);
        foreach ($items as $item) {
            $html .= '<li><a class="fcp-nav-link ' . esc_attr($item->cssClass) . '" href="' . esc_url($item->url) . '"'
                . ($owned ? Interactivity::navigationLink($item->url, $context) : '')
                . ($item->key === $active ? ' aria-current="page"' : '') . '>';
            $html .= self::icon($item) . '<span>' . esc_html($item->label) . '</span></a></li>';
        }
        $html .= '</ul></nav><div class="fcp-content">';
        if ($owned) {
            $html .= '<p role="status" hidden data-wp-bind--hidden="!context.navigationBusy">'
                . esc_html__('Loading…', 'fchub-customer-portal') . '</p>'
                . '<p role="alert" hidden data-wp-bind--hidden="!context.navigationError" data-wp-text="context.navigationError"></p>';
        }
        // The adapter owns notice/custom HTML; views and WordPress own already-rendered body markup, including scripts/forms.
        return $html . $noticeHtml . $body . '</div></div></section>';
    }

    /** The native wrapper and adapter notice have already crossed their trusted boundaries. */
    public static function notice(string $noticeHtml, string $wrapperAttributes): string
    {
        return '<section ' . $wrapperAttributes . '><div class="fcp-message">' . $noticeHtml . '</div></section>';
    }

    private static function activeKey(PortalContext $context, PortalRoute $route): string
    {
        return match ($route->view) {
            View::Home => 'dashboard',
            View::Orders, View::Order => 'purchase-history',
            View::Subscriptions, View::Subscription => 'subscriptions',
            View::Custom => $route->id,
            View::FluentCart => ($key = explode('/', trim($context->location->relativePath, '/'))[0]) === 'subscription' ? 'subscriptions' : $key,
            default => $route->view->value,
        };
    }

    private static function icon(NavItem $item): string
    {
        if ($item->iconHtml !== '') {
            $allowed = [
                'svg' => ['xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true],
                'path' => ['d' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true],
                'circle' => ['cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true],
                'rect' => ['x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'fill' => true],
                'g' => ['fill' => true, 'stroke' => true, 'transform' => true],
            ];
            return '<span class="fcp-nav-icon" aria-hidden="true">' . wp_kses($item->iconHtml, $allowed) . '</span>';
        }
        $url = esc_url($item->iconUrl);
        return $url === '' ? '' : '<img class="fcp-nav-icon" src="' . $url . '" alt="" width="20" height="20">';
    }
}
