<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;

/**
 * Pure HTML renderer for the FluentCart customer dashboard payment-plans tab.
 */
final readonly class CustomerPortalRenderer
{
    /**
     * @param list<array{
     *     sort_key: string,
     *     invoice_label: string,
     *     date_label: string,
     *     title: string,
     *     meta_lines: list<string>,
     *     status_label: string,
     *     status_tone: string,
     *     amount_label: string,
     *     due_label: string,
     *     link_url: string,
     *     pay_url: string
     * }> $rows
     */
    public function renderRows(array $rows): void
    {
        $titleId = 'fchub-payment-plans-title';

        echo '<section class="fct-customer-purchase-history fchub-payment-plans-route" role="region" aria-labelledby="'
            . esc_attr($titleId) . '">';
        echo '<div class="fct-customer-purchase-history-inner">';
        echo '<div>';
        echo '<div class="fct-customer-dashboard-header">';
        echo '<h4 id="' . esc_attr($titleId) . '" class="fct-customer-dashboard-title">' . esc_html__(
            'Payment Plans',
            Constants::TEXT_DOMAIN,
        ) . '</h4>';
        echo '</div>';
        echo '<div class="fct-customer-dashboard-table fchub-payment-plans-table">';
        echo '<div class="order-content-only-mobile" role="list">';

        foreach ($rows as $row) {
            $this->renderMobileRow($row);
        }

        echo '</div>';
        echo '<table class="order-content-only-desktop fchub-payment-plans-table__desktop" role="table" aria-label="'
            . esc_attr(__('Customer payment plans', Constants::TEXT_DOMAIN)) . '">';
        echo '<thead><tr>';
        echo '<th scope="col">' . esc_html__('#', Constants::TEXT_DOMAIN) . '</th>';
        echo '<th scope="col">' . esc_html__('Items', Constants::TEXT_DOMAIN) . '</th>';
        echo '<th scope="col">' . esc_html__('Status', Constants::TEXT_DOMAIN) . '</th>';
        echo '<th scope="col">' . esc_html__('Amount', Constants::TEXT_DOMAIN) . '</th>';
        echo '<th scope="col">' . esc_html__('Due', Constants::TEXT_DOMAIN) . '</th>';
        echo '</tr></thead>';
        echo '<tbody>';

        foreach ($rows as $row) {
            $this->renderDesktopRow($row);
        }

        echo '</tbody></table>';
        echo '</div>';
        echo '</div>';
        echo '</div>';
        echo '</section>';
    }

    public function renderEmpty(string $title, string $message): void
    {
        echo '<div class="fct-customer-dashboard-empty-state fchub-payment-plans-empty" role="status">';
        echo '<div class="fct-empty-icon-box">' . wp_kses($this->menuIconSvg(), $this->allowedSvgTags()) . '</div>';
        echo '<h4>' . esc_html($title) . '</h4>';

        if ($message !== '') {
            echo '<p>' . esc_html($message) . '</p>';
        }

        echo '</div>';
    }

    public function menuIconSvg(): string
    {
        $path = 'M4 4.25C4 3.83579 4.33579 3.5 4.75 3.5H15.25C15.6642 3.5 16 3.83579 16 4.25'
            . 'V15.75C16 16.1642 15.6642 16.5 15.25 16.5H4.75C4.33579 16.5 4 16.1642 4 15.75'
            . 'V4.25ZM5.5 5V15H14.5V5H5.5ZM7 7.25H13V8.5H7V7.25ZM7 10H13V11.25H7V10'
            . 'ZM7 12.75H10.75V14H7V12.75Z';

        return '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20" fill="none">'
            . '<path d="' . $path . '" fill="currentColor"/>'
            . '</svg>';
    }

    /**
     * @param array{
     *     sort_key: string,
     *     invoice_label: string,
     *     date_label: string,
     *     title: string,
     *     meta_lines: list<string>,
     *     status_label: string,
     *     status_tone: string,
     *     amount_label: string,
     *     due_label: string,
     *     link_url: string,
     *     pay_url: string
     * } $row
     */
    private function renderDesktopRow(array $row): void
    {
        echo '<tr>';
        echo '<td class="fchub-payment-plans-table__cell fchub-payment-plans-table__cell--order">';
        echo '<div class="invoice-id-date">';
        echo $this->linkedText($row['link_url'], $row['invoice_label'], 'link text-sm block truncate max-w-[100px]');

        if ($row['date_label'] !== '') {
            echo '<span class="text">' . esc_html($row['date_label']) . '</span>';
        }

        echo '</div>';
        echo '</td>';
        echo '<td class="fchub-payment-plans-table__cell fchub-payment-plans-table__cell--items">';
        echo '<div class="fct-customer-orders-items grid">';
        echo $this->linkedText($row['link_url'], $row['title'], 'fct-customer-orders-items-title');

        foreach ($row['meta_lines'] as $line) {
            echo '<span class="fct-customer-orders-items-sub-title">' . esc_html($line) . '</span>';
        }

        echo '</div>';
        echo '</td>';
        echo '<td class="fchub-payment-plans-table__cell fchub-payment-plans-table__cell--status">'
            . $this->statusBadgeHtml($row['status_label'], $row['status_tone']) . '</td>';
        echo '<td class="fchub-payment-plans-table__cell fchub-payment-plans-table__cell--amount"><span class="text">'
            . esc_html($row['amount_label']) . '</span></td>';
        echo '<td class="fchub-payment-plans-table__cell fchub-payment-plans-table__cell--due">';
        echo '<div class="fchub-payment-plans-table__due-stack">';
        echo '<span class="text">' . esc_html($row['due_label']) . '</span>';
        if ($row['pay_url'] !== '') {
            echo $this->payNowButtonHtml($row['pay_url']);
        }
        echo '</div>';
        echo '</td>';
        echo '</tr>';
    }

    /**
     * @param array{
     *     sort_key: string,
     *     invoice_label: string,
     *     date_label: string,
     *     title: string,
     *     meta_lines: list<string>,
     *     status_label: string,
     *     status_tone: string,
     *     amount_label: string,
     *     due_label: string,
     *     link_url: string,
     *     pay_url: string
     * } $row
     */
    private function renderMobileRow(array $row): void
    {
        echo '<div class="order-content-only-mobile-item fchub-payment-plan-mobile-row" role="listitem" aria-label="'
            . esc_attr(sprintf(
                /* translators: %s: invoice or payment plan label. */
                __('Payment plan summary for %s', Constants::TEXT_DOMAIN),
                $row['invoice_label'],
            )) . '">';
        echo '<div class="item-header">';
        echo '<h3 class="sr-only">' . esc_html__('Payment plan', Constants::TEXT_DOMAIN) . '</h3>';
        echo $this->linkedText($row['link_url'], $row['invoice_label'], 'link text-sm block truncate max-w-[100px]');

        if ($row['date_label'] !== '') {
            echo '<span class="text-system-light text-sm">' . esc_html($row['date_label']) . '</span>';
        }

        echo '</div>';
        echo '<div class="item-body">';
        echo '<div class="fct-customer-orders-items fct-customer-orders-items-2">';
        echo '<div>';
        echo $this->linkedText($row['link_url'], $row['title'], 'fct-customer-orders-items-title');

        foreach ($row['meta_lines'] as $line) {
            echo '<span class="fct-customer-orders-items-sub-title">' . esc_html($line) . '</span>';
        }

        echo '</div>';
        echo '</div>';
        echo '<div class="fchub-payment-plan-mobile-row__footer">';
        echo $this->statusBadgeHtml($row['status_label'], $row['status_tone']);
        echo '<span class="fchub-payment-plan-mobile-row__amount">' . esc_html($row['amount_label']) . '</span>';
        echo '<span class="fchub-payment-plan-mobile-row__due">' . esc_html($row['due_label']) . '</span>';
        echo '</div>';
        if ($row['pay_url'] !== '') {
            echo '<div class="fchub-payment-plan-mobile-row__actions">';
            echo $this->payNowButtonHtml($row['pay_url']);
            echo '</div>';
        }
        echo '</div>';
        echo '</div>';
    }

    private function payNowButtonHtml(string $url): string
    {
        return '<a class="fchub-pp-pay-btn" href="' . esc_url($url) . '">'
            . esc_html__('Pay now', Constants::TEXT_DOMAIN)
            . '</a>';
    }

    private function statusBadgeHtml(string $label, string $tone): string
    {
        return '<span class="badge ' . esc_attr($tone) . '">'
            . esc_html($label) . '</span>';
    }

    private function linkedText(string $url, string $text, string $class): string
    {
        if ($url === '') {
            return '<span class="' . esc_attr($class) . '">' . esc_html($text) . '</span>';
        }

        return '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">' . esc_html($text) . '</a>';
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function allowedSvgTags(): array
    {
        return [
            'svg' => [
                'xmlns' => true,
                'width' => true,
                'height' => true,
                'viewBox' => true,
                'fill' => true,
            ],
            'path' => [
                'd' => true,
                'fill' => true,
            ],
        ];
    }
}
