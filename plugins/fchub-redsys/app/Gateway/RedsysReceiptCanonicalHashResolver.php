<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;

final class RedsysReceiptCanonicalHashResolver
{
    public function __construct(
        private readonly RedsysTransactionLocator $locator = new RedsysTransactionLocator(),
        private readonly RedsysTransactionOrderResolver $orderResolver = new RedsysTransactionOrderResolver()
    ) {
    }

    public function resolve(string $requestedHash): ?string
    {
        $transaction = $this->locator->findByCurrentTransactionUuid($requestedHash);
        if ($transaction) {
            $currentHash = $this->resolveCurrentTransactionHash($transaction);

            if ($currentHash === '' || !hash_equals($requestedHash, $currentHash)) {
                return null;
            }

            return $currentHash;
        }

        return null;
    }

    private function resolveCurrentTransactionHash(object $transaction): string
    {
        $order = $this->orderResolver->resolveForTransaction($transaction);
        if (!is_object($order)) {
            return '';
        }

        $currentTransaction = $this->locator->findCurrentTransactionForOrder($order);
        if (!$currentTransaction) {
            return '';
        }

        return sanitize_text_field(ObjectAccess::getString($currentTransaction, 'uuid'));
    }
}
