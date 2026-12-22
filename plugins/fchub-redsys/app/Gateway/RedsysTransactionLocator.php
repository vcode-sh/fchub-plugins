<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Models\Order;

final class RedsysTransactionLocator
{
    public function __construct(
        private readonly RedsysTransactionGatewayMatcher $transactionMatcher = new RedsysTransactionGatewayMatcher(),
        private readonly RedsysTransactionOrderResolver $orderResolver = new RedsysTransactionOrderResolver(),
        private readonly RedsysTransactionIndex $transactionIndex = new RedsysTransactionIndex()
    ) {
    }

    public function findByCurrentTransactionUuid(string $transactionUuid): ?object
    {
        return $this->transactionMatcher->findByCurrentUuid(trim($transactionUuid));
    }

    public function findByStoredTransactionUuid(string $transactionUuid): ?object
    {
        return $this->findByTrackedIdentifier(
            Constants::META_TRANSACTION_UUID,
            Constants::CONFIG_TRANSACTION_UUID,
            trim($transactionUuid)
        );
    }

    public function findByOrderReference(string $orderReference): ?object
    {
        $orderReference = strtoupper(trim($orderReference));

        if ($orderReference === '') {
            return null;
        }

        $indexedTransactionUuid = $this->transactionIndex->findTransactionUuid($orderReference);
        if ($indexedTransactionUuid !== '') {
            $transaction = $this->findByCurrentTransactionUuid($indexedTransactionUuid)
                ?? $this->findByStoredTransactionUuid($indexedTransactionUuid);

            if ($transaction) {
                return $transaction;
            }
        }

        $directMatches = $this->transactionMatcher->findDirectByOrderReference($orderReference);
        if (count($directMatches) === 1) {
            return $directMatches[0];
        }

        if ($directMatches !== []) {
            $resolvedDirectOrder = $this->resolveUniqueOrderCandidate($directMatches, []);

            return is_object($resolvedDirectOrder)
                ? $this->findCurrentTransactionForOrder($resolvedDirectOrder)
                : null;
        }

        $matchedTransactions = $this->transactionMatcher->findAllByTrackedMeta(
            Constants::META_ORDER_REFERENCE,
            $orderReference
        );
        $matchedOrders = $this->findOrdersByTrackedConfig(Constants::CONFIG_ORDER_REFERENCE, $orderReference);
        $resolvedOrder = $this->resolveUniqueOrderCandidate($matchedTransactions, $matchedOrders);

        if (is_object($resolvedOrder)) {
            if (count($matchedTransactions) === 1) {
                return $matchedTransactions[0];
            }

            return $this->findCurrentTransactionForOrder($resolvedOrder);
        }

        if ($matchedOrders === [] && count($matchedTransactions) === 1) {
            return $matchedTransactions[0];
        }

        return null;
    }

    public function findLatestTransactionForOrder(object $order): ?object
    {
        return $this->transactionMatcher->findLatestForOrder($order);
    }

    public function findCurrentTransactionForOrder(object $order): ?object
    {
        $currentTransactionUuid = $this->orderResolver->extractCurrentTransactionUuid($order);

        if ($currentTransactionUuid !== '') {
            $transaction = $this->findByCurrentTransactionUuid($currentTransactionUuid);
            if ($transaction) {
                return $transaction;
            }
        }

        return $this->findLatestTransactionForOrder($order);
    }

    private function findByTrackedIdentifier(string $metaKey, string $configKey, string $value): ?object
    {
        if ($value === '') {
            return null;
        }

        $transaction = $this->transactionMatcher->findByTrackedMeta($metaKey, $value);
        if ($transaction) {
            return $transaction;
        }

        $order = $this->orderResolver->findByTrackedConfig($configKey, $value);

        if (!$order) {
            return null;
        }

        return $this->findCurrentTransactionForOrder($order);
    }

    /**
     * @return list<object>
     */
    private function findOrdersByTrackedConfig(string $configKey, string $value): array
    {
        $orders = Order::query()
            ->where('payment_method', Constants::GATEWAY_SLUG)
            ->orderBy('id', 'desc')
            ->limit(200)
            ->get();
        $matches = [];

        foreach ($orders as $order) {
            $config = ObjectAccess::getArray($order, 'config');
            $storedValue = trim((string) ($config[$configKey] ?? ''));
            if (
                $configKey === Constants::CONFIG_ORDER_REFERENCE
                    ? strtoupper($storedValue) === strtoupper($value)
                    : $storedValue === $value
            ) {
                $matches[] = $order;
            }
        }

        return $matches;
    }

    /**
     * @param list<object> $matchedTransactions
     * @param list<object> $matchedOrders
     */
    private function resolveUniqueOrderCandidate(array $matchedTransactions, array $matchedOrders): ?object
    {
        $ordersByKey = [];

        foreach ($matchedTransactions as $transaction) {
            $order = $this->orderResolver->resolveForTransaction($transaction);

            if (!is_object($order)) {
                continue;
            }

            $ordersByKey[$this->orderCandidateKey($order)] = $order;
        }

        foreach ($matchedOrders as $order) {
            $ordersByKey[$this->orderCandidateKey($order)] = $order;
        }

        if (count($ordersByKey) !== 1) {
            return null;
        }

        return array_values($ordersByKey)[0];
    }

    private function orderCandidateKey(object $order): string
    {
        $orderId = ObjectAccess::getInt($order, 'id');

        if ($orderId > 0) {
            return 'id:' . $orderId;
        }

        return 'object:' . spl_object_id($order);
    }
}
