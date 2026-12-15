<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\Download;

defined('ABSPATH') || exit;

final readonly class DownloadsView
{
    public function __construct(private PortalUrls $urls, private string $shopUrl = '')
    {
    }

    /** @param Page<Download> $page */
    public function render(Page $page): string
    {
        $html = '<section class="fcp-view">' . Parts::heading(__('Downloads', 'fchub-customer-portal'));
        if ($page->items === []) {
            $message = $page->total > 0
                ? __('No downloads on this page.', 'fchub-customer-portal')
                : __('No downloads available.', 'fchub-customer-portal');
            return $html . Parts::empty($message, $this->shopUrl)
                . Parts::pagination($page, $this->urls, 'downloads') . '</section>';
        }
        $html .= '<ul class="fcp-grid">';
        foreach ($page->items as $download) {
            $html .= '<li class="fcp-card"><h3>' . esc_html($download->title) . '</h3><p class="fcp-muted">'
                . esc_html($download->fileSize) . '</p><a class="wp-element-button" href="' . esc_url($download->url) . '">'
                . esc_html__('Download', 'fchub-customer-portal') . '</a></li>';
        }
        return $html . '</ul>' . Parts::pagination($page, $this->urls, 'downloads') . '</section>';
    }
}
