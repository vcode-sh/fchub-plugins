<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Domain\PortalUrls;
use FChubCustomerPortal\Domain\Data\Order;

defined('ABSPATH') || exit;

final readonly class OrderView
{
    public function __construct(private Display $display, private PortalUrls $urls)
    {
    }

    public function render(Order $order): string
    {
        $slots = ['before_summary', 'after_summary', 'after_licenses', 'after_subscriptions', 'after_downloads', 'after_transactions', 'end_of_order'];
        $html = '<section class="fcp-view">' . Parts::heading($order->invoiceNo ?: $order->uuid)
            . '<p><a href="' . esc_url($this->urls->url('purchase-history')) . '"' . Interactivity::ownedLink() . '>'
            . esc_html__('All orders', 'fchub-customer-portal') . '</a></p>'
            . '<dl class="fcp-meta">' . Parts::meta(__('Date', 'fchub-customer-portal'), $this->display->date($order->createdAt))
            . Parts::meta(__('Status', 'fchub-customer-portal'), $this->display->status($order->status))
            . Parts::meta(__('Payment status', 'fchub-customer-portal'), $this->display->status($order->paymentStatus))
            . Parts::meta(__('Payment method', 'fchub-customer-portal'), esc_html($order->paymentMethod ?: '—')) . '</dl>';
        $html .= Parts::slots($order->sectionParts, ['before_summary']);
        $html .= '<section class="fcp-card"><h3>' . esc_html__('Order summary', 'fchub-customer-portal')
            . '</h3><div class="fcp-table-wrap"><table class="fcp-table"><thead><tr>';
        foreach (['Product', 'Quantity', 'Unit price', 'Total'] as $label) {
            $html .= '<th scope="col">' . esc_html($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($order->lines as $line) {
            $title = esc_html($line->title);
            if ($line->url !== '' && esc_url($line->url) !== '') {
                $title = '<a href="' . esc_url($line->url) . '">' . $title . '</a>';
            }
            $html .= '<tr><th scope="row">';
            if ($line->image !== '' && esc_url($line->image) !== '') {
                $html .= '<img src="' . esc_url($line->image) . '" alt="" width="64" height="64" loading="lazy">';
            }
            $html .= $title;
            if ($line->variationTitle !== '') {
                $html .= '<p class="fcp-muted">' . esc_html($line->variationTitle) . '</p>';
            }
            foreach ($line->metaLines as $meta) {
                $html .= '<p class="fcp-muted">' . esc_html($meta['label']) . ': ' . esc_html($meta['value']) . '</p>';
            }
            $html .= '</th><td>'
                . esc_html((string) $line->quantity) . '</td><td>' . $this->display->money($line->unitPrice)
                . '</td><td>' . $this->display->money($line->lineTotal) . '</td></tr>';
        }
        $html .= '</tbody></table></div><dl class="fcp-meta">';
        foreach (
            ['Subtotal' => $order->subtotal, 'Discount' => $order->discount, 'Shipping' => $order->shipping,
            'Tax' => $order->tax, 'Total' => $order->total, 'Refunded' => $order->refunded] as $label => $amount
        ) {
            $html .= Parts::meta($label, $this->display->money($amount));
        }
        $html .= '</dl></section>' . Parts::slots($order->sectionParts, ['after_summary']) . '<div class="fcp-grid">';
        foreach (['Billing address' => $order->billingAddressText, 'Shipping address' => $order->shippingAddressText] as $label => $address) {
            $html .= '<section class="fcp-card"><h3>' . esc_html($label) . '</h3><p>' . nl2br(esc_html($address ?: '—')) . '</p></section>';
        }
        $html .= '</div>' . Parts::slots($order->sectionParts, ['after_licenses', 'after_subscriptions', 'after_downloads'])
            . Parts::transactions($order->transactions, $this->display)
            . Parts::slots($order->sectionParts, ['after_transactions', 'end_of_order']) . Parts::remaining($order->sectionParts, $slots);
        return $html . '</section>';
    }
}
