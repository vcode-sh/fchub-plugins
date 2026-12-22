<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\Constants;

final class RedsysHandoffTransactionResolver
{
    private readonly RedsysTransactionOrderResolver $orderResolver;

    public function __construct(
        private readonly RedsysTransactionLocator $locator,
        ?RedsysTransactionOrderResolver $orderResolver = null
    ) {
        $this->orderResolver = $orderResolver ?? new RedsysTransactionOrderResolver();
    }

    public function resolve(string $requestedHash, string $handoffToken): ?object
    {
        $transaction = $this->locator->findByCurrentTransactionUuid($requestedHash);

        if (
            $transaction
            && $this->isCurrentTransactionHash($transaction, $requestedHash)
            && $this->hasValidHandoffAccess($transaction, $handoffToken)
        ) {
            return $transaction;
        }

        return null;
    }

    private function isCurrentTransactionHash(object $transaction, string $requestedHash): bool
    {
        $requestedHash = trim($requestedHash);
        if ($requestedHash === '') {
            return false;
        }

        $order = $this->orderResolver->resolveForTransaction($transaction);
        if (!is_object($order)) {
            return hash_equals(sanitize_text_field(ObjectAccess::getString($transaction, 'uuid')), $requestedHash);
        }

        $currentTransaction = $this->locator->findCurrentTransactionForOrder($order);
        if (!is_object($currentTransaction)) {
            return false;
        }

        $currentHash = sanitize_text_field(ObjectAccess::getString($currentTransaction, 'uuid'));

        return $currentHash !== '' && hash_equals($currentHash, $requestedHash);
    }

    private function hasValidHandoffAccess(object $transaction, string $handoffToken): bool
    {
        $handoffToken = trim($handoffToken);
        if ($handoffToken === '') {
            return false;
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        $order = $this->orderResolver->resolveForTransaction($transaction);
        $config = is_object($order) ? ObjectAccess::getArray($order, 'config') : [];

        $storedToken = trim((string) ($meta[Constants::META_HANDOFF_TOKEN] ?? $config[Constants::CONFIG_HANDOFF_TOKEN] ?? ''));
        if ($storedToken === '' || !hash_equals($storedToken, $handoffToken)) {
            return false;
        }

        $handoffAt = trim((string) ($meta[Constants::META_HANDOFF_AT] ?? $config[Constants::CONFIG_HANDOFF_AT] ?? ''));
        $timestamp = $handoffAt !== '' ? strtotime($handoffAt) : false;
        $age = is_int($timestamp) ? (time() - $timestamp) : -1;

        return is_int($timestamp)
            && $timestamp > 0
            && $age >= -60
            && $age <= Constants::HANDOFF_TOKEN_TTL_SECONDS;
    }
}
