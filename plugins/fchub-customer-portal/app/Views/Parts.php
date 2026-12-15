<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Views;

use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\Transaction;
use FChubCustomerPortal\Domain\PortalUrls;

defined('ABSPATH') || exit;

/** Shared read-view markup. Extension fragments have already crossed the registered server HTML boundary. */
final readonly class Parts
{
    /**
     * @param array<string, string> $parts
     * @param list<string> $slots
     */
    public static function slots(array $parts, array $slots): string
    {
        $html = '';
        foreach ($slots as $slot) {
            $html .= $parts[$slot] ?? '';
        }
        return $html;
    }

    /**
     * @param array<string, string> $parts
     * @param list<string> $known
     */
    public static function remaining(array $parts, array $known): string
    {
        return implode('', array_diff_key($parts, array_fill_keys($known, true)));
    }

    /** @param Page<mixed> $page */
    public static function pagination(Page $page, PortalUrls $urls, string $path, string $search = ''): string
    {
        if (!$page->hasNext() && !$page->hasPrevious()) {
            return '';
        }
        $html = '<nav class="fcp-pagination" aria-label="' . esc_attr__('Pagination', 'fchub-customer-portal') . '">';
        foreach ([-1 => __('Previous', 'fchub-customer-portal'), 1 => __('Next', 'fchub-customer-portal')] as $offset => $label) {
            if (($offset === -1 && !$page->hasPrevious()) || ($offset === 1 && !$page->hasNext())) {
                continue;
            }
            $url = $urls->url($path, ['fcp_page' => $page->currentPage + $offset, 'fcp_search' => $search !== '' ? $search : null]);
            $html .= '<a href="' . esc_url($url) . '"' . Interactivity::ownedLink() . '>' . esc_html($label) . '</a>';
        }
        return $html . '</nav>';
    }

    public static function empty(string $message, string $shopUrl): string
    {
        $html = '<div class="fcp-empty"><p>' . esc_html($message) . '</p>';
        if ($shopUrl !== '' && esc_url($shopUrl) !== '') {
            $html .= '<a class="wp-element-button" href="' . esc_url($shopUrl) . '">'
                . esc_html__('Browse shop', 'fchub-customer-portal') . '</a>';
        }
        return $html . '</div>';
    }

    public static function heading(string $title): string
    {
        return '<header class="fcp-view-header"><h2>' . esc_html($title) . '</h2></header>';
    }

    public static function meta(string $label, string $escapedValue): string
    {
        return '<div><dt>' . esc_html($label) . '</dt><dd>' . $escapedValue . '</dd></div>';
    }

    /** @param list<Transaction> $transactions */
    public static function transactions(array $transactions, Display $display): string
    {
        if ($transactions === []) {
            return '';
        }
        $html = '<section class="fcp-card"><h3>' . esc_html__('Transactions', 'fchub-customer-portal') . '</h3>'
            . '<div class="fcp-table-wrap"><table class="fcp-table"><thead><tr>';
        foreach (['Invoice', 'Date', 'Status', 'Payment method', 'Total', 'Receipt'] as $label) {
            $html .= '<th scope="col">' . esc_html($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($transactions as $transaction) {
            $html .= '<tr><th scope="row">' . esc_html($transaction->invoiceNo ?: $transaction->uuid) . '</th><td>'
                . $display->date($transaction->createdAt) . '</td><td>' . $display->status($transaction->status)
                . '</td><td>' . esc_html($transaction->paymentMethodTitle) . '</td><td>' . $display->money($transaction->total) . '</td><td>';
            if ($transaction->receiptUrl !== '' && esc_url($transaction->receiptUrl) !== '') {
                $html .= '<a href="' . esc_url($transaction->receiptUrl) . '">' . esc_html__('Receipt', 'fchub-customer-portal') . '</a>';
            }
            $html .= '</td></tr>';
        }
        return $html . '</tbody></table></div></section>';
    }
}
