<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

use FChubCustomerPortal\Domain\Data\DashboardSummary;
use FChubCustomerPortal\Domain\Data\Download;
use FChubCustomerPortal\Domain\Data\Fields;
use FChubCustomerPortal\Domain\Data\Order;
use FChubCustomerPortal\Domain\Data\LicenseSummary;
use FChubCustomerPortal\Domain\Data\OrderSummary;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\PortalDataError;
use FChubCustomerPortal\Domain\Data\Profile;
use FChubCustomerPortal\Domain\Data\Subscription;
use FChubCustomerPortal\Domain\Data\SubscriptionSummary;

defined('ABSPATH') || exit;

/**
 * The portal's only data source: FluentCart's customer-profile API, read as the current user.
 *
 * Every call passes every parameter its endpoint reads. FluentCart's request singleton merges
 * params across in-process calls, so an omitted key silently inherits the previous call's value.
 */
final readonly class PortalApi
{
    public const PER_PAGE = 10;

    public function __construct(private RestTransport $transport)
    {
    }

    public function dashboard(): DashboardSummary
    {
        return DashboardSummary::fromApi($this->read('', []));
    }

    /** @return Page<OrderSummary> */
    public function orders(int $page, string $search): Page
    {
        $body = $this->read('orders', ['page' => $page, 'per_page' => self::PER_PAGE, 'search' => $search]);

        return Page::fromApi($body->fields('orders'), OrderSummary::fromApi(...));
    }

    public function order(string $uuid): ?Order
    {
        $body = $this->readDetail('orders/' . $uuid);

        return $body === null ? null : Order::fromApi($body->fields('order'), $body->htmlParts('section_parts'));
    }

    /** @return Page<SubscriptionSummary> */
    public function subscriptions(int $page): Page
    {
        $body = $this->read('subscriptions', ['page' => $page, 'per_page' => self::PER_PAGE]);

        return Page::fromApi($body->fields('subscriptions'), SubscriptionSummary::fromApi(...));
    }

    public function subscription(string $uuid): ?Subscription
    {
        $body = $this->readDetail('subscriptions/' . $uuid);

        return $body === null ? null : Subscription::fromApi($body->fields('subscription'), $body->htmlParts('section_parts'));
    }

    /** @return Page<Download> */
    public function downloads(int $page): Page
    {
        $body = $this->read('downloads', ['page' => $page, 'per_page' => self::PER_PAGE]);

        return Page::fromApi($body->fields('downloads'), Download::fromApi(...));
    }

    /** @return Page<LicenseSummary> */
    public function licenses(int $page): Page
    {
        $result = $this->read('licenses', ['page' => $page, 'per_page' => self::PER_PAGE])->fields('licenses');

        return Page::fromApi($result, LicenseSummary::fromApi(...));
    }

    public function hasProfileSections(): bool
    {
        return $this->read('sections', ['filter' => 'profile_sections'])->list('sections') !== [];
    }

    public function profile(): Profile
    {
        return Profile::fromApi($this->read('profile', [])->fields('data'));
    }

    /** @param array<string, scalar> $query */
    private function read(string $route, array $query): Fields
    {
        $result = $this->transport->get($route, $query);
        if ($result->status < 200 || $result->status >= 300) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostics are escaped at the HTML boundary.
            throw PortalDataError::http($route, $result->status, self::message($result->body));
        }

        $body = $result->body;
        if (
            $route === 'licenses' && is_array($body) && is_array($body['licenses'] ?? null)
            && ($body['licenses']['data'] ?? null) === [] && ($body['licenses']['total'] ?? null) === 0
            && !array_key_exists('current_page', $body['licenses']) && !array_key_exists('last_page', $body['licenses'])
        ) {
            // FluentCart deliberately omits pagination for a logged-in non-buyer.
            $body['licenses']['current_page'] = 1;
            $body['licenses']['last_page'] = 1;
        }

        return Fields::of($body, $route === '' ? 'index' : $route);
    }

    /** FluentCart answers 422 for a UUID the customer does not own; treat it like 404. */
    private function readDetail(string $route): ?Fields
    {
        $result = $this->transport->get($route, []);

        return match (true) {
            $result->status === 404, $result->status === 422 => null,
            $result->status >= 200 && $result->status < 300 => Fields::of($result->body, $route),
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Domain diagnostics are escaped at the HTML boundary.
            default => throw PortalDataError::http($route, $result->status, self::message($result->body)),
        };
    }

    private static function message(mixed $body): string
    {
        return is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : '';
    }
}
