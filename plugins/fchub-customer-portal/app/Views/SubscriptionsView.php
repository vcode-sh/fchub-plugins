<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\SubscriptionSummary;

defined('ABSPATH') || exit;

final readonly class SubscriptionsView
{
    public function __construct(private Display $display, private PortalUrls $urls, private string $shopUrl = '')
    {
    }

    /** @param Page<SubscriptionSummary> $page */
    public function render(Page $page): string
    {
        $html = '<section class="fcp-view">' . Parts::heading(__('Subscriptions', 'fchub-customer-portal'));
        if ($page->items === []) {
            $message = $page->total > 0
                ? __('No subscriptions on this page.', 'fchub-customer-portal')
                : __('No subscriptions yet.', 'fchub-customer-portal');
            return $html . Parts::empty($message, $this->shopUrl)
                . Parts::pagination($page, $this->urls, 'subscriptions') . '</section>';
        }
        $html .= '<div class="fcp-grid">';
        foreach ($page->items as $subscription) {
            $html .= '<article class="fcp-card"><h3><a href="'
                . esc_url($this->urls->url('subscription/' . rawurlencode($subscription->uuid))) . '"' . Interactivity::ownedLink() . '>'
                . esc_html($subscription->title) . '</a></h3>' . $this->display->status($subscription->status)
                . '<dl class="fcp-meta">' . Parts::meta(__('Next billing', 'fchub-customer-portal'), $this->display->date($subscription->nextBillingDate))
                . Parts::meta(__('Payment method', 'fchub-customer-portal'), esc_html($subscription->paymentMethodTitle ?: '—')) . '</dl></article>';
        }
        return $html . '</div>' . Parts::pagination($page, $this->urls, 'subscriptions') . '</section>';
    }
}
