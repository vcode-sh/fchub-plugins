<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Navigation;

use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\FluentCart\PortalGate;

defined('ABSPATH') || exit;

/** Builds available destinations before applying customer presentation preferences. */
final readonly class NavItems
{
    public function __construct(private PortalGate $gate)
    {
    }

    /**
     * @param array<array-key, mixed> $sections
     * @return list<NavItem>
     */
    public function forCustomer(PortalContext $context, array $sections = []): array
    {
        $items = $this->gate->navigation($this->base($context, false), $context->location->baseUrl);
        $remaining = [];
        foreach ($items as $item) {
            $remaining[$item->key] = $item;
        }
        $result = [];
        foreach ($sections as $section) {
            $key = is_array($section) && is_string($section['key'] ?? null) ? $section['key'] : '';
            if (!isset($remaining[$key])) {
                continue;
            }
            $item = $remaining[$key];
            unset($remaining[$key]);
            if (($section['visible'] ?? true) === false) {
                continue;
            }
            $label = is_string($section['label'] ?? null) && trim($section['label']) !== ''
                ? trim($section['label']) : $item->label;
            $result[] = new NavItem($item->key, $label, $item->url, $item->iconHtml, $item->iconUrl, $item->cssClass);
        }
        return [...$result, ...array_values($remaining)];
    }

    /** @return list<NavItem> */
    public function catalogue(PortalContext $context): array
    {
        return $this->gate->navigation($this->base($context, true), $context->location->baseUrl);
    }

    /** @return list<NavItem> */
    private function base(PortalContext $context, bool $catalogue): array
    {
        $urls = new PortalUrls($context->location->baseUrl);
        $items = [
            new NavItem('dashboard', __('Dashboard', 'fchub-customer-portal'), $urls->url()),
            new NavItem('purchase-history', __('Purchase History', 'fchub-customer-portal'), $urls->url('purchase-history')),
        ];
        if ($catalogue || $context->customer->hasSubscriptions) {
            $items[] = new NavItem('subscriptions', __('Subscription Plans', 'fchub-customer-portal'), $urls->url('subscriptions'));
        }
        if ($catalogue || $context->routing->licensesEnabled) {
            $items[] = new NavItem('licenses', __('Licenses', 'fchub-customer-portal'), $urls->url('licenses'));
        }
        $items[] = new NavItem('downloads', __('Downloads', 'fchub-customer-portal'), $urls->url('downloads'));
        if ($catalogue || $context->routing->reviewsEnabled) {
            $items[] = new NavItem('reviews', __('My Reviews', 'fchub-customer-portal'), $urls->url('reviews'));
        }
        $items[] = new NavItem('profile', __('Profile', 'fchub-customer-portal'), $urls->url('profile'));
        return $items;
    }
}
