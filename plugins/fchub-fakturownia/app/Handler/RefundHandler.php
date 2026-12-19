<?php

namespace FChubFakturownia\Handler;

defined('ABSPATH') || exit;

use FChubFakturownia\API\FakturowniaAPI;
use FChubFakturownia\Integration\FakturowniaSettings;
use FluentCart\App\Models\Order;
use FluentCart\Framework\Support\Arr;

class RefundHandler
{
    private FakturowniaAPI $api;

    public function __construct(FakturowniaAPI $api)
    {
        $this->api = $api;
    }

    /**
     * Log a warning for partial refunds — full correction invoices are not appropriate
     * and partial correction support is not yet implemented.
     */
    public function handlePartialRefund(Order $order): void
    {
        $order->addLog(
            __('Fakturownia: Partial refund detected', 'fchub-fakturownia'),
            __('Automatic corrections support full refunds only. Create a partial correction manually in Fakturownia.', 'fchub-fakturownia'),
            'warning',
            'Fakturownia'
        );
    }

    /**
     * Create correction invoice for a refunded order
     */
    public function createCorrectionInvoice(Order $order): array
    {
        $originalInvoiceId = $order->getMeta('_fakturownia_invoice_id');

        if (!$originalInvoiceId) {
            $order->addLog(
                __('Fakturownia: Cannot create correction', 'fchub-fakturownia'),
                __('No original invoice found for this order.', 'fchub-fakturownia'),
                'warning',
                'Fakturownia'
            );
            return ['error' => __('No original invoice found.', 'fchub-fakturownia')];
        }

        // Fast-path check before acquiring advisory lock
        if ($order->getMeta('_fakturownia_correction_id')) {
            return ['error' => __('Correction invoice already exists.', 'fchub-fakturownia')];
        }

        $lockName = $this->acquireOrderLock((int) $order->id);
        if ($lockName === false) {
            return ['error' => __('Correction invoice creation is already in progress for this order.', 'fchub-fakturownia')];
        }

        try {
            // Re-check meta after lock acquisition to prevent concurrent duplicate corrections.
            if ($order->getMeta('_fakturownia_correction_id')) {
                return ['error' => __('Correction invoice already exists.', 'fchub-fakturownia')];
            }

            $reason = mb_substr(sprintf(
                /* translators: %s: FluentCart order number. */
                __('Refund - Order #%s', 'fchub-fakturownia'),
                $order->invoice_no ?: $order->id
            ), 0, 256);

            $sendToKsef = FakturowniaSettings::isKsefAutoSend();

            // Fetch original invoice to build explicit zero-out correction positions
            $originalInvoice = $this->api->getInvoice((int) $originalInvoiceId);

            if (!isset($originalInvoice['error']) && !empty($originalInvoice['positions'])) {
                $positions = $this->buildZeroCorrectionPositions($originalInvoice);
                $result = $this->api->createCorrection((int) $originalInvoiceId, $reason, $positions, $sendToKsef);
            } else {
                // Fallback: position-less correction (Fakturownia auto-zeroes)
                $result = $this->api->createCorrection((int) $originalInvoiceId, $reason, [], $sendToKsef);
            }

            if (isset($result['error'])) {
                $order->addLog(
                    __('Fakturownia: Correction invoice failed', 'fchub-fakturownia'),
                    $result['error'],
                    'error',
                    'Fakturownia'
                );
                return $result;
            }

            // Store correction meta
            $order->updateMeta('_fakturownia_correction_id', Arr::get($result, 'id'));
            $order->updateMeta('_fakturownia_correction_number', Arr::get($result, 'number', ''));

            // Track KSeF status if submitted — normalize demo_ prefix from sandbox
            if ($sendToKsef) {
                $govStatus = Arr::get($result, 'gov_status');
                if ($govStatus) {
                    if (str_starts_with($govStatus, 'demo_')) {
                        $govStatus = substr($govStatus, 5);
                    }
                    $order->updateMeta('_fakturownia_correction_ksef_status', $govStatus);
                }
                $govId = Arr::get($result, 'gov_id');
                if ($govId) {
                    $order->updateMeta('_fakturownia_correction_ksef_id', $govId);
                }
                $govLink = Arr::get($result, 'gov_verification_link');
                if ($govLink) {
                    $order->updateMeta('_fakturownia_correction_ksef_link', $govLink);
                }
            }

            $order->addLog(
                __('Fakturownia: Correction invoice created', 'fchub-fakturownia'),
                sprintf(
                    /* translators: 1: correction number, 2: original invoice number. */
                    __('Correction %1$s created for invoice %2$s', 'fchub-fakturownia'),
                    Arr::get($result, 'number', ''),
                    $order->getMeta('_fakturownia_invoice_number')
                ),
                'info',
                'Fakturownia'
            );

            return $result;
        } finally {
            $this->releaseOrderLock($lockName);
        }
    }

    /**
     * Acquire a per-order MySQL advisory lock to prevent concurrent duplicate corrections.
     *
     * @return string|null|false Lock name on success, null when $wpdb is unavailable, false on contention.
     */
    private function acquireOrderLock(int $orderId)
    {
        global $wpdb;

        if ($orderId <= 0 || !is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return null;
        }

        $lockName = 'fchub_fkt_corr_' . $orderId;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock coordination.
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lockName, 5));

        if ($acquired === null || (int) $acquired !== 1) {
            return false;
        }

        return $lockName;
    }

    private function releaseOrderLock(?string $lockName): void
    {
        if ($lockName === null || $lockName === '') {
            return;
        }

        global $wpdb;

        if (!is_object($wpdb) || !method_exists($wpdb, 'prepare') || !method_exists($wpdb, 'get_var')) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Advisory lock coordination.
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lockName));
    }

    /**
     * Build correction positions that zero out all original invoice items
     */
    private function buildZeroCorrectionPositions(array $originalInvoice): array
    {
        $positions = [];

        foreach ($originalInvoice['positions'] as $position) {
            $positions[] = [
                'name'              => $position['name'] ?? __('Item', 'fchub-fakturownia'),
                'kind'              => 'correction',
                'quantity'          => 0,
                'quantity_unit'     => $position['quantity_unit'] ?? 'szt',
                'total_price_gross' => 0,
                'tax'               => $position['tax'] ?? 23,
                'correction_before_attributes' => [
                    'kind'              => 'correction_before',
                    'quantity'          => $position['quantity'] ?? 1,
                    'total_price_gross' => $position['total_price_gross'] ?? 0,
                    'tax'               => $position['tax'] ?? 23,
                ],
            ];
        }

        return $positions;
    }
}
