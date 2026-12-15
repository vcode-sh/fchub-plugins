<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Domain\Data\{CustomerIdentity, Download, OrderSummary, SubscriptionSummary};
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Frontend\Interactivity;

defined('ABSPATH') || exit;

/** Small Home snapshots retain item metadata and a route to each complete destination. */
final readonly class WidgetView
{
    public function __construct(private Display $display, private PortalUrls $urls, private bool $preview = false)
    {
    }

    public function greeting(CustomerIdentity $customer): string
    {
        $title = $customer->name === '' ? __('Welcome back', 'fchub-customer-portal')
            : sprintf(/* translators: %s: customer name. */ __('Welcome back, %s', 'fchub-customer-portal'), $customer->name);
        $html = $this->heading($title);
        if ($customer->email !== '') {
            $html .= '<p class="fcp-muted">' . esc_html($customer->email) . '</p>';
        }
        return $html . '<p>' . esc_html__('View your orders, manage subscriptions and download your files.', 'fchub-customer-portal') . '</p>';
    }

    /** @param list<OrderSummary> $orders */
    public function recentOrders(array $orders): string
    {
        $html = $this->heading(__('Recent orders', 'fchub-customer-portal'));
        if ($orders === []) {
            $html .= Parts::empty(__('No orders found.', 'fchub-customer-portal'), '');
        } else {
            $html .= '<ul class="fcp-grid">';
            foreach ($orders as $order) {
                $html .= '<li class="fcp-card">' . $this->link('order/' . rawurlencode($order->uuid), $order->invoiceNo ?: $order->uuid)
                    . '<p>' . esc_html(implode(', ', $order->productTitles)) . '</p>' . $this->display->status($order->status)
                    . '<dl class="fcp-meta">' . Parts::meta(__('Date', 'fchub-customer-portal'), $this->display->date($order->createdAt))
                    . Parts::meta(__('Total', 'fchub-customer-portal'), $this->display->money($order->total));
                if ($order->renewalsCount > 0) {
                    $html .= Parts::meta(__('Renewals', 'fchub-customer-portal'), esc_html((string) $order->renewalsCount));
                }
                $html .= '</dl></li>';
            }
            $html .= '</ul>';
        }
        return $html . $this->destination('purchase-history', __('View all orders', 'fchub-customer-portal'));
    }

    /** @param list<SubscriptionSummary> $subscriptions */
    public function activeSubscriptions(array $subscriptions): string
    {
        $html = $this->heading(__('Active subscriptions', 'fchub-customer-portal'));
        if ($subscriptions === []) {
            $html .= Parts::empty(__('No active subscriptions.', 'fchub-customer-portal'), '');
        } else {
            $html .= '<ul class="fcp-grid">';
            foreach ($subscriptions as $subscription) {
                $html .= '<li class="fcp-card">' . $this->link('subscription/' . rawurlencode($subscription->uuid), $subscription->title)
                    . $this->display->status($subscription->status) . '<dl class="fcp-meta">'
                    . Parts::meta(__('Next billing', 'fchub-customer-portal'), $this->display->date($subscription->nextBillingDate))
                    . Parts::meta(__('Payment method', 'fchub-customer-portal'), esc_html($subscription->paymentMethodTitle ?: '—')) . '</dl></li>';
            }
            $html .= '</ul>';
        }
        return $html . $this->destination('subscriptions', __('View all subscriptions', 'fchub-customer-portal'));
    }

    /** @param list<Download> $downloads */
    public function downloads(array $downloads): string
    {
        $html = $this->heading(__('Downloads', 'fchub-customer-portal'));
        if ($downloads === []) {
            $html .= Parts::empty(__('No downloads available.', 'fchub-customer-portal'), '');
        } else {
            $html .= '<ul class="fcp-grid">';
            foreach ($downloads as $download) {
                $html .= '<li class="fcp-card"><p><strong>' . esc_html($download->title) . '</strong></p><p class="fcp-muted">'
                    . esc_html($download->fileSize) . '</p><a class="wp-element-button" href="' . esc_url($this->preview ? '#' : $download->url) . '">'
                    . esc_html__('Download', 'fchub-customer-portal') . '</a></li>';
            }
            $html .= '</ul>';
        }
        return $html . $this->destination('downloads', __('View all downloads', 'fchub-customer-portal'));
    }

    private function heading(string $title): string
    {
        return '<header class="fcp-view-header"><h3>' . esc_html($title) . '</h3></header>';
    }

    private function link(string $path, string $label): string
    {
        return '<a href="' . esc_url($this->preview ? '#' : $this->urls->url($path)) . '"'
            . ($this->preview ? '' : Interactivity::ownedLink()) . '>' . esc_html($label) . '</a>';
    }

    private function destination(string $path, string $label): string
    {
        return '<p>' . $this->link($path, $label) . '</p>';
    }
}
