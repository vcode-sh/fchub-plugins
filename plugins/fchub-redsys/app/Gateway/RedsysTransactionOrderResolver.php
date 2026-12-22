<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Models\Order;

final class RedsysTransactionOrderResolver
{
    public function findByTrackedConfig(string $configKey, string $value): ?object
    {
        if ($value === '') {
            return null;
        }

        $orders = Order::query()
            ->where('payment_method', Constants::GATEWAY_SLUG)
            ->orderBy('id', 'desc')
            ->limit(200)
            ->get();

        foreach ($orders as $order) {
            if (!$this->orderConfigMatches($order, $configKey, $value)) {
                continue;
            }

            return $order;
        }

        return null;
    }

    public function extractCurrentTransactionUuid(object $order): string
    {
        $config = ObjectAccess::getArray($order, 'config');

        return trim((string) ($config[Constants::CONFIG_TRANSACTION_UUID] ?? ''));
    }

    public function resolveForTransaction(object $transaction): ?object
    {
        $order = ObjectAccess::get($transaction, 'order');

        if (is_object($order)) {
            return $order;
        }

        $orderId = ObjectAccess::getInt($transaction, 'order_id');

        if ($orderId <= 0) {
            return null;
        }

        $order = Order::query()
            ->where('id', $orderId)
            ->first();

        return is_object($order) ? $order : null;
    }

    private function orderConfigMatches(object $order, string $configKey, string $value): bool
    {
        $config = ObjectAccess::getArray($order, 'config');
        $storedValue = trim((string) ($config[$configKey] ?? ''));

        if ($configKey === Constants::CONFIG_ORDER_REFERENCE) {
            return strtoupper($storedValue) === strtoupper(trim($value));
        }

        return $storedValue === $value;
    }
}
