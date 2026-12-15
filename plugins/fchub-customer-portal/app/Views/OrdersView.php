<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\OrderSummary;

defined('ABSPATH') || exit;

final readonly class OrdersView
{
    public function __construct(private Display $display, private PortalUrls $urls, private string $shopUrl = '')
    {
    }

    /** @param Page<OrderSummary> $page */
    public function render(Page $page, string $search): string
    {
        $html = '<section class="fcp-view">' . Parts::heading(__('Orders', 'fchub-customer-portal'));
        $html .= '<form data-wp-on--submit="actions.search" method="get" action="' . esc_url($this->urls->url('purchase-history')) . '"><label>'
            . esc_html__('Search orders', 'fchub-customer-portal') . '<input type="search" name="fcp_search" value="'
            . esc_attr($search) . '"></label><button class="wp-element-button" type="submit">'
            . esc_html__('Search', 'fchub-customer-portal') . '</button></form>';
        if ($page->items === []) {
            $message = $page->total > 0
                ? __('No orders on this page.', 'fchub-customer-portal')
                : __('No orders found.', 'fchub-customer-portal');
            return $html . Parts::empty($message, $this->shopUrl)
                . Parts::pagination($page, $this->urls, 'purchase-history', $search) . '</section>';
        }
        $html .= '<div class="fcp-table-wrap"><table class="fcp-table"><thead><tr>';
        foreach (['Order', 'Date', 'Products', 'Status', 'Total'] as $label) {
            $html .= '<th scope="col">' . esc_html($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($page->items as $order) {
            $html .= '<tr><th scope="row"><a href="' . esc_url($this->urls->url('order/' . rawurlencode($order->uuid))) . '"' . Interactivity::ownedLink() . '>'
                . esc_html($order->invoiceNo ?: $order->uuid) . '</a></th><td>' . $this->display->date($order->createdAt)
                . '</td><td>' . esc_html(implode(', ', $order->productTitles));
            if ($order->renewalsCount > 0) {
                $html .= '<p class="fcp-muted">' . esc_html__('Renewals', 'fchub-customer-portal') . ': ' . esc_html((string) $order->renewalsCount) . '</p>';
            }
            $html .= '</td><td>' . $this->display->status($order->status) . '</td><td>' . $this->display->money($order->total) . '</td></tr>';
        }
        return $html . '</tbody></table></div>' . Parts::pagination($page, $this->urls, 'purchase-history', $search) . '</section>';
    }
}
