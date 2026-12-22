<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;

/**
 * Pure HTML view renderer for FluentCart admin payment-plan widgets and customer order panels.
 */
final readonly class OrderWidgetRenderer
{
    private const MAX_DISPLAY_VALUE_LENGTH = 160;

    public function __construct(
        private PaymentPlanDisplay $display = new PaymentPlanDisplay(),
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function wrapWidget(string $title, string $subtitle, string $content): array
    {
        return [
            'title' => $title,
            'sub_title' => $subtitle,
            'subtitle' => $subtitle,
            'type' => 'html',
            'content' => $content,
        ];
    }

    /**
     * @param array<string, mixed> $details
     */
    public function renderAdminOrderStatus(array $details): string
    {
        $viewState = is_array($details['view_state'] ?? null) ? $details['view_state'] : [];
        $productTitle = $this->stringValue($details['source_product_title'] ?? '');

        return '<section class="fchub-payment-plan-order-widget" aria-label="' . esc_attr(__(
            'Payment plan status',
            Constants::TEXT_DOMAIN,
        )) . '">'
            . '<dl class="fchub-payment-plan-order-widget__list">'
            . ($productTitle !== '' ? $this->row(__('Product', Constants::TEXT_DOMAIN), $productTitle) : '')
            . $this->htmlRow(
                __('Schedule status', Constants::TEXT_DOMAIN),
                $this->statusBadgeHtml(
                    $this->stringValue($viewState['status'] ?? ''),
                    $this->stringValue($viewState['tone'] ?? 'info'),
                ),
            )
            . $this->row(__('Upcoming payment', Constants::TEXT_DOMAIN), $this->stringValue($details['upcoming_payment_text'] ?? ''))
            . $this->row(__('Due date', Constants::TEXT_DOMAIN), $this->stringValue($viewState['due_text'] ?? ''))
            . $this->adminRelatedOrderRow($details)
            . $this->row(__('Collection', Constants::TEXT_DOMAIN), $this->stringValue($details['collection_label'] ?? ''))
            . $this->adminScheduleRow($details)
            . $this->row(__('Order role', Constants::TEXT_DOMAIN), $this->stringValue($details['role_label'] ?? ''))
            . '</dl>'
            . '</section>';
    }

    /**
     * @param array<string, mixed> $details
     */
    public function renderCustomerOrderPanel(array $details): string
    {
        $viewState = is_array($details['view_state'] ?? null) ? $details['view_state'] : [];
        $paymentLink = $this->stringValue($details['payment_link'] ?? '');
        $headerNote = $this->stringValue($details['header_note'] ?? '');
        $productTitle = $this->stringValue($details['source_product_title'] ?? '');
        $sourceOrderReference = ! empty($details['is_deposit_order'])
            ? ''
            : $this->stringValue($details['source_order_reference'] ?? '');

        $paymentLinkHtml = $paymentLink !== ''
            ? '<div class="fchub-payment-plan-account-panel__actions"><a class="fchub-payment-plan-account-panel__pay" href="' . esc_url($paymentLink) . '">'
                . esc_html($this->display->payRemainingBalanceLabel())
                . '</a>'
                . '</div>'
            : '';

        return '<section class="fchub-payment-plan-account-panel fct-single-order-body" aria-label="' . esc_attr(__(
            'Payment plan details',
            Constants::TEXT_DOMAIN,
        )) . '">'
            . '<div class="fct-order-summary-wrap">'
            . '<header class="fct-order-summary-header fchub-payment-plan-account-panel__header">'
            . '<h2 class="fct-order-summary-header-title">' . esc_html__('Payment plan', Constants::TEXT_DOMAIN) . '</h2>'
            . ($headerNote !== '' ? '<p class="fchub-payment-plan-account-panel__header-note">' . esc_html($headerNote) . '</p>' : '')
            . '</header>'
            . '<div class="fct-order-summary-body">'
            . '<dl class="fchub-payment-plan-account-panel__list">'
            . ($productTitle !== '' ? $this->row(__('Product', Constants::TEXT_DOMAIN), $productTitle) : '')
            . $this->htmlRow(
                __('Status', Constants::TEXT_DOMAIN),
                $this->statusBadgeHtml(
                    $this->stringValue($viewState['status'] ?? ''),
                    $this->stringValue($viewState['tone'] ?? 'info'),
                ),
            )
            . $this->row(__('Upcoming payment', Constants::TEXT_DOMAIN), $this->stringValue($details['upcoming_payment_text'] ?? ''))
            . $this->row(__('Due date', Constants::TEXT_DOMAIN), $this->stringValue($viewState['due_text'] ?? ''))
            . ($sourceOrderReference !== '' ? $this->row(__('Original order', Constants::TEXT_DOMAIN), $sourceOrderReference) : '')
            . $this->row(__('Collection', Constants::TEXT_DOMAIN), $this->stringValue($details['collection_label'] ?? ''))
            . '</dl>'
            . $paymentLinkHtml
            . '</div>'
            . '</div>'
            . '</section>';
    }

    /**
     * @param list<array{
     *     title: string,
     *     status_label: string,
     *     status_tone: string,
     *     deposit: string,
     *     balance: string,
     *     due: string,
     *     schedule_uuid: string,
     *     deposit_order_id: int,
     *     balance_order_id: int
     * }> $rows
     */
    public function renderCustomerSchedulesTable(array $rows): string
    {
        $rowsHtml = '';
        foreach ($rows as $row) {
            $rowsHtml .= $this->customerScheduleRowHtml($row);
        }

        return '<section class="fchub-payment-plan-order-widget fchub-pp-customer-widget" aria-label="'
            . esc_attr(__('Customer payment plans', Constants::TEXT_DOMAIN)) . '">'
            . '<div class="fchub-pp-admin-table-wrap">'
            . '<table class="fchub-pp-admin-table">'
            . '<thead><tr>'
            . '<th>' . esc_html__('Product', Constants::TEXT_DOMAIN) . '</th>'
            . '<th>' . esc_html__('Status', Constants::TEXT_DOMAIN) . '</th>'
            . '<th>' . esc_html__('Deposit', Constants::TEXT_DOMAIN) . '</th>'
            . '<th>' . esc_html__('Remaining', Constants::TEXT_DOMAIN) . '</th>'
            . '<th>' . esc_html__('Due date', Constants::TEXT_DOMAIN) . '</th>'
            . '<th>' . esc_html__('Links', Constants::TEXT_DOMAIN) . '</th>'
            . '</tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody>'
            . '</table></div></section>';
    }

    /**
     * @param array{
     *     status_label: string,
     *     status_tone: string,
     *     balance_text: string,
     *     due_text: string,
     *     deposit_order_id: int,
     *     deposit_order_reference: string,
     *     schedule_uuid: string,
     *     schedule_id: int
     * } $summary
     */
    public function renderSubscriptionSummary(array $summary): string
    {
        $depositOrderId = $summary['deposit_order_id'];
        $uuid = $summary['schedule_uuid'];
        $scheduleId = $summary['schedule_id'];

        return '<section class="fchub-payment-plan-order-widget" aria-label="'
            . esc_attr(__('Payment plan status', Constants::TEXT_DOMAIN)) . '">'
            . '<dl class="fchub-payment-plan-order-widget__list">'
            . $this->htmlRow(
                __('Status', Constants::TEXT_DOMAIN),
                $this->statusBadgeHtml($summary['status_label'], $summary['status_tone']),
            )
            . $this->row(__('Remaining balance', Constants::TEXT_DOMAIN), $summary['balance_text'])
            . $this->row(__('Due date', Constants::TEXT_DOMAIN), $summary['due_text'])
            . ($depositOrderId > 0
                ? $this->htmlRow(
                    __('Deposit order', Constants::TEXT_DOMAIN),
                    '<a class="fchub-pp-link" href="' . esc_url($this->orderAdminUrl($depositOrderId)) . '">'
                    . esc_html($summary['deposit_order_reference']) . '</a>',
                )
                : '')
            . ($uuid !== ''
                ? $this->htmlRow(
                    __('Schedule', Constants::TEXT_DOMAIN),
                    '<a class="fchub-pp-link" href="' . esc_url($this->scheduleAdminUrl($uuid)) . '">'
                    . esc_html($scheduleId > 0 ? '#' . $scheduleId : $uuid) . '</a>',
                )
                : '')
            . '</dl></section>';
    }

    /**
     * @param array{deposit: string, due: string, collection: string}|null $planSummary
     */
    public function renderProductSummary(string $configUrl, ?array $planSummary): string
    {
        if ($planSummary === null) {
            return '<div class="fchub-pp-product-widget fchub-pp-product-widget--empty">'
                . '<a class="fchub-pp-link" href="' . esc_url($configUrl) . '">'
                . esc_html__('Set up a payment plan →', Constants::TEXT_DOMAIN)
                . '</a></div>';
        }

        return '<section class="fchub-payment-plan-order-widget fchub-pp-product-widget" aria-label="'
            . esc_attr(__('Product payment plan summary', Constants::TEXT_DOMAIN)) . '">'
            . '<dl class="fchub-payment-plan-order-widget__list">'
            . $this->row(__('Deposit', Constants::TEXT_DOMAIN), $planSummary['deposit'])
            . $this->row(__('Due', Constants::TEXT_DOMAIN), $planSummary['due'])
            . $this->row(__('Collection', Constants::TEXT_DOMAIN), $planSummary['collection'])
            . '</dl>'
            . '<div class="fchub-pp-product-widget__actions">'
            . '<a class="fchub-pp-link" href="' . esc_url($configUrl) . '">'
            . esc_html__('Configure payment plan', Constants::TEXT_DOMAIN)
            . '</a></div></section>';
    }

    /**
     * @param array{
     *     title: string,
     *     status_label: string,
     *     status_tone: string,
     *     deposit: string,
     *     balance: string,
     *     due: string,
     *     schedule_uuid: string,
     *     deposit_order_id: int,
     *     balance_order_id: int
     * } $row
     */
    private function customerScheduleRowHtml(array $row): string
    {
        $links = [];
        if ($row['schedule_uuid'] !== '') {
            $links[] = '<a class="fchub-pp-link" href="' . esc_url($this->scheduleAdminUrl($row['schedule_uuid'])) . '">'
                . esc_html__('Schedule', Constants::TEXT_DOMAIN) . '</a>';
        }
        if ($row['deposit_order_id'] > 0) {
            $links[] = '<a class="fchub-pp-link" href="' . esc_url($this->orderAdminUrl($row['deposit_order_id'])) . '">'
                . esc_html__('Deposit', Constants::TEXT_DOMAIN) . '</a>';
        }
        if ($row['balance_order_id'] > 0) {
            $links[] = '<a class="fchub-pp-link" href="' . esc_url($this->orderAdminUrl($row['balance_order_id'])) . '">'
                . esc_html__('Balance', Constants::TEXT_DOMAIN) . '</a>';
        }

        return '<tr>'
            . '<td>' . esc_html($row['title']) . '</td>'
            . '<td>' . $this->statusBadgeHtml($row['status_label'], $row['status_tone']) . '</td>'
            . '<td>' . esc_html($row['deposit']) . '</td>'
            . '<td>' . esc_html($row['balance']) . '</td>'
            . '<td>' . esc_html($row['due']) . '</td>'
            . '<td>' . implode(' · ', $links) . '</td>'
            . '</tr>';
    }

    /**
     * @param array<string, mixed> $details
     */
    private function adminScheduleRow(array $details): string
    {
        $uuid = $this->stringValue($details['schedule_uuid'] ?? '');
        $scheduleId = $this->stringValue($details['schedule_id'] ?? '');

        if ($uuid !== '') {
            $label = $scheduleId !== '' ? '#' . $scheduleId : $uuid;

            return $this->htmlRow(
                __('Schedule', Constants::TEXT_DOMAIN),
                '<a class="fchub-pp-link" href="' . esc_url($this->scheduleAdminUrl($uuid)) . '">'
                . esc_html($this->displayValue($label)) . '</a>',
            );
        }

        if ($scheduleId === '') {
            return '';
        }

        return $this->row(__('Schedule ID', Constants::TEXT_DOMAIN), $this->displayValue($scheduleId));
    }

    /**
     * @param array<string, mixed> $details
     */
    private function adminRelatedOrderRow(array $details): string
    {
        if (! empty($details['is_deposit_order'])) {
            $relatedId = (int) ($details['related_balance_order_id'] ?? 0);
            if ($relatedId <= 0) {
                return '';
            }

            return $this->htmlRow(
                __('Balance order', Constants::TEXT_DOMAIN),
                '<a class="fchub-pp-link" href="' . esc_url($this->orderAdminUrl($relatedId)) . '">'
                . esc_html($this->stringValue($details['related_balance_order_reference'] ?? '')) . '</a>',
            );
        }

        $depositOrderId = (int) ($details['deposit_order_id'] ?? 0);
        $depositReference = $this->stringValue($details['deposit_order_reference'] ?? '');

        if ($depositOrderId > 0) {
            return $this->htmlRow(
                __('Original order', Constants::TEXT_DOMAIN),
                '<a class="fchub-pp-link" href="' . esc_url($this->orderAdminUrl($depositOrderId)) . '">'
                . esc_html($depositReference) . '</a>',
            );
        }

        return $depositReference !== ''
            ? $this->row(__('Original order', Constants::TEXT_DOMAIN), $depositReference)
            : '';
    }

    private function row(string $label, string $value): string
    {
        return '<div class="fchub-payment-plan-order-widget__row">'
            . '<dt>' . esc_html($label) . '</dt>'
            . '<dd>' . esc_html($value) . '</dd>'
            . '</div>';
    }

    private function htmlRow(string $label, string $valueHtml): string
    {
        return '<div class="fchub-payment-plan-order-widget__row">'
            . '<dt>' . esc_html($label) . '</dt>'
            . '<dd>' . $valueHtml . '</dd>'
            . '</div>';
    }

    private function statusBadgeHtml(string $label, string $tone): string
    {
        return '<span class="fchub-pp-badge fchub-pp-badge--' . esc_attr($tone) . '">'
            . esc_html($label)
            . '</span>';
    }

    private function displayValue(string $value): string
    {
        if (strlen($value) <= self::MAX_DISPLAY_VALUE_LENGTH) {
            return $value;
        }

        return substr($value, 0, self::MAX_DISPLAY_VALUE_LENGTH - 3) . '...';
    }

    private function scheduleAdminUrl(string $uuid): string
    {
        if (class_exists('\\FluentCart\\App\\Hooks\\Handlers\\ModuleImportMap')) {
            return admin_url('admin.php?page=fluent-cart#/payment-plans/schedules/' . rawurlencode($uuid));
        }

        return admin_url('admin.php?page=' . Constants::PLUGIN_SLUG . '#/schedules/' . rawurlencode($uuid));
    }

    private function orderAdminUrl(int $orderId): string
    {
        return admin_url('admin.php?page=fluent-cart#/orders/' . $orderId . '/view');
    }

    private function stringValue(mixed $value): string
    {
        if ($value === null || is_scalar($value)) {
            return trim((string) $value);
        }

        $encoded = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? trim($encoded) : '';
    }
}
