<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\LicenseSummary;

defined('ABSPATH') || exit;

final readonly class LicensesView
{
    public function __construct(private Display $display, private PortalUrls $urls, private string $shopUrl = '')
    {
    }

    /** @param Page<LicenseSummary> $page */
    public function render(Page $page): string
    {
        $html = '<section class="fcp-view">' . Parts::heading(__('Licenses', 'fchub-customer-portal'));
        if ($page->items === []) {
            $message = $page->total > 0
                ? __('No licenses on this page.', 'fchub-customer-portal')
                : __('No licenses yet.', 'fchub-customer-portal');
            return $html . Parts::empty($message, $this->shopUrl)
                . Parts::pagination($page, $this->urls, 'licenses') . '</section>';
        }
        $html .= '<div class="fcp-grid">';
        foreach ($page->items as $license) {
            $expiry = $license->expiration === '' || strtolower($license->expiration) === 'lifetime'
                ? esc_html__('Lifetime', 'fchub-customer-portal') : $this->display->date($license->expiration);
            $limit = $license->activationLimit === 0 ? __('Unlimited', 'fchub-customer-portal') : (string) $license->activationLimit;
            $html .= '<article class="fcp-card"><h3>' . esc_html($license->title) . '</h3><p>' . esc_html($license->subtitle)
                . '</p><p><code>' . esc_html($license->key) . '</code></p>' . $this->display->status($license->status)
                . '<dl class="fcp-meta">' . Parts::meta(__('Expiration', 'fchub-customer-portal'), $expiry)
                . Parts::meta(__('Activations', 'fchub-customer-portal'), esc_html($license->activationCount . ' / ' . $limit))
                . '</dl><a href="' . esc_url($this->urls->url('licenses/' . rawurlencode($license->key) . '/view')) . '">'
                . esc_html__('View license', 'fchub-customer-portal') . '</a></article>';
        }
        return $html . '</div>' . Parts::pagination($page, $this->urls, 'licenses') . '</section>';
    }
}
