<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

final class RedsysSubscriptionRenewalContextStore
{
    private const OPTION_PREFIX = 'fchub_redsys_subscription_renewal_context_';

    public function persist(int|string $subscriptionId, RedsysMitRenewalContext $context): void
    {
        update_option($this->optionName($subscriptionId), [
            'context_id' => $context->fingerprint(),
            'subscription_reference' => $context->subscriptionReference,
            'order_reference' => $context->orderReference,
            'amount' => $context->amount,
            'currency' => $context->currency,
            'description' => $context->description,
            'attempt' => $context->attempt,
            'mode' => $context->mode(),
            'merchant_code' => $context->merchantCode(),
            'terminal' => $context->terminal(),
            'signature_key_fingerprint' => $context->signatureKeyFingerprint(),
        ], false);
    }

    public function get(int|string $subscriptionId, ?int $attempt = null, ?string $contextId = null): ?RedsysMitRenewalContext
    {
        $stored = $this->readStored($subscriptionId);

        if (!is_array($stored)) {
            return null;
        }

        $storedAttempt = (int) ($stored['attempt'] ?? 1);
        if ($attempt !== null && $storedAttempt !== $attempt) {
            return null;
        }

        $storedContextId = is_scalar($stored['context_id'] ?? null) ? (string) $stored['context_id'] : '';
        $expectedContextId = $contextId !== null ? trim($contextId) : null;

        if ($storedContextId !== '' && $expectedContextId !== null && $expectedContextId === '') {
            return null;
        }

        if (
            $storedContextId !== ''
            && $expectedContextId !== null
            && !hash_equals($storedContextId, $expectedContextId)
        ) {
            return null;
        }

        try {
            return new RedsysMitRenewalContext(
                (string) ($stored['subscription_reference'] ?? ''),
                (string) ($stored['order_reference'] ?? ''),
                (int) ($stored['amount'] ?? 0),
                (string) ($stored['currency'] ?? ''),
                (string) ($stored['description'] ?? ''),
                $storedAttempt,
                is_scalar($stored['mode'] ?? null) ? (string) $stored['mode'] : null,
                is_scalar($stored['merchant_code'] ?? null) ? (string) $stored['merchant_code'] : null,
                is_scalar($stored['terminal'] ?? null) ? (string) $stored['terminal'] : null,
                null,
                is_scalar($stored['signature_key_fingerprint'] ?? null)
                    ? (string) $stored['signature_key_fingerprint']
                    : null
            );
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    public function hasStoredContext(int|string $subscriptionId): bool
    {
        return is_array($this->readStored($subscriptionId));
    }

    public function matchesScheduledContext(int|string $subscriptionId, int $attempt, string $contextId): bool
    {
        $stored = $this->readStored($subscriptionId);
        if (!is_array($stored)) {
            return false;
        }

        if ((int) ($stored['attempt'] ?? 1) !== $attempt) {
            return false;
        }

        $storedContextId = is_scalar($stored['context_id'] ?? null) ? (string) $stored['context_id'] : '';
        $expectedContextId = trim($contextId);

        return $storedContextId !== ''
            && $expectedContextId !== ''
            && hash_equals($storedContextId, $expectedContextId);
    }

    public function isProcessed(int|string $subscriptionId, RedsysMitRenewalContext $context): bool
    {
        $value = get_option($this->processedOptionName($subscriptionId, $context), null);

        if (is_array($value)) {
            return (int) ($value['processed_at'] ?? 0) > 0;
        }

        return in_array($value, [true, 1, '1', 'yes'], true);
    }

    public function markProcessed(int|string $subscriptionId, RedsysMitRenewalContext $context): void
    {
        update_option($this->processedOptionName($subscriptionId, $context), [
            'processed_at' => time(),
        ], false);
    }

    public function delete(int|string $subscriptionId): void
    {
        delete_option($this->optionName($subscriptionId));
    }

    private function optionName(int|string $subscriptionId): string
    {
        return self::OPTION_PREFIX . hash('sha256', $this->normalizeSubscriptionId($subscriptionId));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readStored(int|string $subscriptionId): ?array
    {
        $stored = get_option($this->optionName($subscriptionId), null);

        return is_array($stored) ? $stored : null;
    }

    private function processedOptionName(int|string $subscriptionId, RedsysMitRenewalContext $context): string
    {
        return self::OPTION_PREFIX . 'processed_' . hash(
            'sha256',
            $this->normalizeSubscriptionId($subscriptionId) . '|' . $context->fingerprint()
        );
    }

    private function normalizeSubscriptionId(int|string $subscriptionId): string
    {
        $normalized = trim((string) $subscriptionId);

        if ($normalized === '') {
            throw new \InvalidArgumentException('Redsys subscription id is required.');
        }

        return $normalized;
    }
}
