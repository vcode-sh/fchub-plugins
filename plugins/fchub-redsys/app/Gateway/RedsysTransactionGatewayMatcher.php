<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\OrderTransaction;

final class RedsysTransactionGatewayMatcher
{
    public function __construct(
        private readonly RedsysTransactionOrderResolver $orderResolver = new RedsysTransactionOrderResolver()
    ) {
    }

    public function findByCurrentUuid(string $transactionUuid): ?object
    {
        if ($transactionUuid === '') {
            return null;
        }

        $transaction = OrderTransaction::query()
            ->where('uuid', $transactionUuid)
            ->first();

        if (!is_object($transaction) || !$this->isRedsysTransaction($transaction)) {
            return null;
        }

        return $transaction;
    }

    public function findByTrackedMeta(string $metaKey, string $value): ?object
    {
        return $this->findAllByTrackedMeta($metaKey, $value)[0] ?? null;
    }

    /**
     * @return list<object>
     */
    public function findAllByTrackedMeta(string $metaKey, string $value): array
    {
        if ($value === '') {
            return [];
        }

        $matchesByKey = [];

        if ($metaKey === Constants::META_ORDER_REFERENCE) {
            $directMatches = $this->findDirectByOrderReference($value);
            if ($directMatches !== []) {
                return $directMatches;
            }
        }

        $transactions = OrderTransaction::query()
            ->where('payment_method', Constants::GATEWAY_SLUG)
            ->orderBy('id', 'desc')
            ->limit(200)
            ->get();

        foreach ($transactions as $transaction) {
            if (!$this->isRedsysTransaction($transaction) || !$this->isChargeTransaction($transaction)) {
                continue;
            }

            $meta = ObjectAccess::getArray($transaction, 'meta');
            $metaValue = trim((string) ($meta[$metaKey] ?? ''));

            if ($metaKey === Constants::META_ORDER_REFERENCE) {
                $normalizedTarget = strtoupper($value);
                $vendorChargeId = strtoupper(trim(ObjectAccess::getString($transaction, 'vendor_charge_id')));

                if (strtoupper($metaValue) !== $normalizedTarget && $vendorChargeId !== $normalizedTarget) {
                    continue;
                }
            } elseif ($metaValue !== $value) {
                continue;
            }

            $matchesByKey[$this->transactionKey($transaction)] = $transaction;
        }

        return array_values($matchesByKey);
    }

    public function findLatestForOrder(object $order): ?object
    {
        $orderId = ObjectAccess::getInt($order, 'id');

        if ($orderId <= 0) {
            return null;
        }

        $transactions = OrderTransaction::query()
            ->where('order_id', $orderId)
            ->latest()
            ->get();

        foreach ($transactions as $transaction) {
            if ($this->isRedsysTransaction($transaction) && $this->isChargeTransaction($transaction)) {
                return $transaction;
            }
        }

        return null;
    }

    /**
     * @return list<object>
     */
    public function findDirectByOrderReference(string $orderReference): array
    {
        $trimmed = trim($orderReference);
        if ($trimmed === '') {
            return [];
        }

        $candidates = array_values(array_unique([
            $trimmed,
            strtoupper($trimmed),
            strtolower($trimmed),
        ]));
        $matchesByKey = [];

        $rows = OrderTransaction::query()
            ->where('payment_method', Constants::GATEWAY_SLUG)
            ->whereIn('vendor_charge_id', $candidates)
            ->get();

        foreach ($rows as $transaction) {
            if (!$this->isRedsysTransaction($transaction) || !$this->isChargeTransaction($transaction)) {
                continue;
            }

            $matchesByKey[$this->transactionKey($transaction)] = $transaction;
        }

        return array_values($matchesByKey);
    }

    private function isChargeTransaction(object $transaction): bool
    {
        $type = strtolower(trim(ObjectAccess::getString($transaction, 'transaction_type', Status::TRANSACTION_TYPE_CHARGE)));

        return $type === '' || $type === Status::TRANSACTION_TYPE_CHARGE;
    }

    private function transactionKey(object $transaction): string
    {
        $id = ObjectAccess::getInt($transaction, 'id');
        if ($id > 0) {
            return 'id:' . $id;
        }

        $uuid = trim(ObjectAccess::getString($transaction, 'uuid'));
        if ($uuid !== '') {
            return 'uuid:' . $uuid;
        }

        return 'object:' . spl_object_id($transaction);
    }

    private function isRedsysTransaction(object $transaction): bool
    {
        $paymentMethod = trim(ObjectAccess::getString($transaction, 'payment_method'));

        if ($paymentMethod !== '') {
            return $paymentMethod === Constants::GATEWAY_SLUG;
        }

        $order = $this->orderResolver->resolveForTransaction($transaction);

        if (is_object($order)) {
            return ObjectAccess::getString($order, 'payment_method') === Constants::GATEWAY_SLUG;
        }

        return false;
    }
}
