<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FChubPaymentPlans\Support\Constants;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderItem;

final readonly class NativeBalanceOrderItemFactory
{
    public function __construct(
        private BalanceOrderIdentity $identity = new BalanceOrderIdentity(),
    ) {
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $checkout
     */
    public function create(Order $order, array $schedule, array $snapshot, array $checkout): void
    {
        $query = OrderItem::query();
        $creator = [$query, 'create'];
        if (! is_callable($creator)) {
            return;
        }

        $amount = (int) $schedule['balance_amount'];
        $source = $this->identity->contextFromSchedule($schedule);
        $creator([
            'order_id' => (int) $order->id,
            'post_id' => (int) ($schedule['product_id'] ?? 0),
            'object_id' => (int) ($schedule['variation_id'] ?? 0),
            'post_title' => $this->identity->settlementPostTitle($source),
            'title' => $this->identity->settlementLineTitle($source),
            'fulfillment_type' => 'digital',
            'payment_type' => 'onetime',
            'quantity' => 1,
            'unit_price' => $amount,
            'subtotal' => $amount,
            'tax_amount' => 0,
            'discount_total' => 0,
            'refund_total' => 0,
            'line_total' => $amount,
            'rate' => 1,
            'other_info' => [
                'is_custom' => true,
                'fchub_payment_plan_balance' => $checkout + [
                    'source_product_id' => (int) ($schedule['product_id'] ?? 0),
                    'source_variation_id' => (int) ($schedule['variation_id'] ?? 0),
                    'source_product_title' => $source['product_title'],
                    'source_item_title' => $source['item_title'],
                    'source_order_invoice_no' => $source['invoice_no'],
                    'source_order_uuid' => $source['order_uuid'],
                    Constants::BALANCE_ORDER_SETTLEMENT_KEY => 'yes',
                ],
            ],
            'line_meta' => [
                'fchub_payment_plan' => $snapshot,
                Constants::BALANCE_ORDER_SETTLEMENT_KEY => [
                    'schedule_id' => (int) ($schedule['id'] ?? 0),
                    'source_product_id' => (int) ($schedule['product_id'] ?? 0),
                    'source_variation_id' => (int) ($schedule['variation_id'] ?? 0),
                    'source_product_title' => $source['product_title'],
                    'source_item_title' => $source['item_title'],
                    'source_order_invoice_no' => $source['invoice_no'],
                    'source_order_uuid' => $source['order_uuid'],
                ],
            ],
        ]);
    }
}
