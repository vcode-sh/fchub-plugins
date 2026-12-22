<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FluentCart\App\Models\Order;

/**
 * Keeps a balance order out of the stock count. The deposit order has taken the unit; the balance order names the same
 * product, so FluentCart would take a second one, or give back the one that the deposit order still holds.
 *
 * FluentCart moves stock by the order's `stock_movement` ledger: a line recorded with no units moves nothing when the
 * order is paid, canceled or refunded, and a committed entry tells a repeated checkout that nothing is left to reserve.
 */
final readonly class BalanceOrderStock
{
    private const string LEDGER = 'stock_movement';

    public function __construct(private PaymentPlanOrderMeta $orderMeta = new PaymentPlanOrderMeta())
    {
    }

    /**
     * Has to run before FluentCart's own stock keeping on the same event.
     *
     * @param array<string, mixed> $data
     */
    public function keepUnits(array $data): void
    {
        $order = $data['order'] ?? null;
        if (
            ! $order instanceof Order
            || ! in_array($this->orderMeta->role($order), [PaymentPlanOrderRole::Balance, PaymentPlanOrderRole::RenewalBalance], true)
        ) {
            return;
        }

        // Up to 1.1.0 a balance order could take units of its own. FluentCart has to return those itself.
        $ledger = $order->getMeta(self::LEDGER, []);
        if (is_array($ledger) && $this->unitsIn($ledger) > 0) {
            return;
        }

        $ledger = ['held_by_deposit_order' => ['committed' => 1]];
        foreach ($order->order_items ?? [] as $item) {
            if (is_object($item) && isset($item->id)) {
                $ledger[(int) $item->id] = ['on_hold' => 0, 'committed' => 0];
            }
        }
        $order->updateMeta(self::LEDGER, $ledger);
    }

    /**
     * @param array<mixed> $ledger
     */
    private function unitsIn(array $ledger): int
    {
        $units = 0;
        foreach ($ledger as $entry) {
            $units += is_array($entry) ? (int) ($entry['on_hold'] ?? 0) + (int) ($entry['committed'] ?? 0) : 0;
        }

        return $units;
    }
}
