<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;

final class BalanceSettlementCompatibilityHooks
{
    public function register(): void
    {
        add_filter('fluent_cart/order/expected_license_count', [$this, 'expectedLicenseCount'], 99, 2);
        add_filter('fluent_cart/licensing/license_create_data', [$this, 'blockLicenseCreation'], 1, 2);
        add_filter('fluent_cart/single_order_downloads', [$this, 'filterDownloads'], 99, 2);
        add_filter('fluent_cart/product_download/can_be_downloaded', [$this, 'blockSettlementDownloads'], 99, 2);
        add_filter('fluent_cart/order/view', [$this, 'filterOrderView'], 99, 2);
    }

    /**
     * @param array<string, mixed> $args
     */
    public function expectedLicenseCount(int $expectedLicenseCount, array $args): int
    {
        return $this->hasSettlementItems($args['order_items'] ?? null) ? 0 : $expectedLicenseCount;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>|\WP_Error
     */
    public function blockLicenseCreation(array|\WP_Error $data, array $context): array|\WP_Error
    {
        if ($this->isSettlementOrder($context['order'] ?? null)) {
            return new \WP_Error(
                'fchub_payment_plan_balance_settlement_license_blocked',
                'Balance settlement orders do not issue licenses.',
            );
        }

        return $data;
    }

    /**
     * @param list<array<string, mixed>> $downloadData
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function filterDownloads(array $downloadData, array $data): array
    {
        return $this->isSettlementOrder($data['order'] ?? null) ? [] : $downloadData;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function blockSettlementDownloads(bool $canBeDownloaded, array $data): bool
    {
        $orders = $data['orders'] ?? null;
        if (! is_iterable($orders)) {
            return $canBeDownloaded;
        }

        $sawSettlementOrder = false;

        foreach ($orders as $order) {
            if (! $this->isSettlementOrder($order)) {
                return $canBeDownloaded;
            }

            $sawSettlementOrder = true;
        }

        return $sawSettlementOrder ? false : $canBeDownloaded;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function filterOrderView(array $order, array $args): array
    {
        unset($args);

        if (! $this->isSettlementOrder($order)) {
            return $order;
        }

        $sourceInvoiceNo = $this->sourceInvoiceNo($order);
        if (($order['invoice_no'] ?? '') === '' && $sourceInvoiceNo !== '') {
            $order['invoice_no'] = $sourceInvoiceNo . ' / balance';
        }

        $order['payment_plan_source_reference'] = $sourceInvoiceNo !== ''
            ? '#' . $sourceInvoiceNo
            : '';
        $order['licenses'] = [];
        $order['has_missing_licenses'] = false;

        foreach ($order['order_items'] ?? [] as $index => $item) {
            $sourceTitle = $this->sourceProductTitleFromItem($item);
            if ($sourceTitle !== '') {
                $order['order_items'][$index]['post_title'] = $sourceTitle;
            }

            if (($item['title'] ?? '') === '' || ($item['title'] ?? '') === 'Scheduled balance') {
                $order['order_items'][$index]['title'] = 'Remaining balance';
            }
        }

        return $order;
    }

    private function isSettlementOrder(mixed $order): bool
    {
        if (is_object($order) && method_exists($order, 'getMeta')) {
            if ((string) $order->getMeta(Constants::ORDER_META_ROLE, '') === 'balance') {
                return true;
            }

            return $this->hasSettlementItems($order->order_items ?? null);
        }

        if (is_array($order)) {
            $role = $order[Constants::ORDER_META_ROLE]
                ?? $order['meta'][Constants::ORDER_META_ROLE]
                ?? $order['order_meta'][Constants::ORDER_META_ROLE]
                ?? '';

            if (is_scalar($role) && (string) $role === 'balance') {
                return true;
            }

            if (is_array($order['config'] ?? null) && ! empty($order['config'][Constants::BALANCE_ORDER_SETTLEMENT_KEY])) {
                return true;
            }

            return $this->hasSettlementItems($order['order_items'] ?? null);
        }

        return false;
    }

    private function hasSettlementItems(mixed $orderItems): bool
    {
        if (! is_iterable($orderItems)) {
            return false;
        }

        foreach ($orderItems as $item) {
            $otherInfo = $this->arrayValue($item, 'other_info');
            $lineMeta = $this->arrayValue($item, 'line_meta');

            if (($otherInfo[Constants::BALANCE_ORDER_SETTLEMENT_KEY] ?? '') === 'yes') {
                return true;
            }

            if (($otherInfo['fchub_payment_plan_balance'][Constants::BALANCE_ORDER_SETTLEMENT_KEY] ?? '') === 'yes') {
                return true;
            }

            if (is_array($lineMeta[Constants::BALANCE_ORDER_SETTLEMENT_KEY] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function sourceInvoiceNo(array $order): string
    {
        foreach ($order['order_items'] ?? [] as $item) {
            $otherInfo = $this->arrayValue($item, 'other_info');
            $invoiceNo = $otherInfo['fchub_payment_plan_balance']['source_order_invoice_no'] ?? '';
            if (is_scalar($invoiceNo) && trim((string) $invoiceNo) !== '') {
                return trim((string) $invoiceNo);
            }
        }

        return '';
    }

    private function sourceProductTitleFromItem(mixed $item): string
    {
        $otherInfo = $this->arrayValue($item, 'other_info');
        $title = $otherInfo['fchub_payment_plan_balance']['source_product_title'] ?? '';

        return is_scalar($title) ? trim((string) $title) : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayValue(mixed $item, string $key): array
    {
        if (is_object($item) && isset($item->{$key}) && is_array($item->{$key})) {
            return $item->{$key};
        }

        if (is_array($item) && isset($item[$key]) && is_array($item[$key])) {
            return $item[$key];
        }

        return [];
    }
}
