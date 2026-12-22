<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Support\RedsysAdvisoryLock;

final class RedsysMitRenewalAttemptLedger
{
    private const OPTION_PREFIX = 'fchub_redsys_mit_attempt_';
    private const LOCK_NAMESPACE = 'mitl';
    private const LOCK_OPTION_PREFIX = 'fchub_redsys_mit_ledger_lock_';
    private const STATUS_SUBMITTED = 'submitted';
    private const STATUS_SUCCESS = 'success';
    private const STATUS_REJECTED = 'rejected';
    private const STATUS_UNKNOWN = 'unknown';
    private const STATUS_REMOTE_SUCCESS_NEEDS_REVIEW = 'remote_success_needs_review';

    public function reserve(int|string $subscriptionId, RedsysMitRenewalContext $context): bool
    {
        $optionName = $this->optionName($subscriptionId, $context);
        $lockName = RedsysAdvisoryLock::buildLockName(self::LOCK_NAMESPACE, $optionName);
        $lockOption = self::LOCK_OPTION_PREFIX . hash('sha256', $optionName);

        return RedsysAdvisoryLock::withLock($lockName, $lockOption, 30, 2, function () use (
            $optionName,
            $context
        ): bool {
            if ($this->readAttempt($optionName) !== null) {
                return false;
            }

            $reservationToken = bin2hex(random_bytes(16));
            $added = add_option($optionName, [
                'status' => self::STATUS_SUBMITTED,
                'reserved_at' => time(),
                'reservation_token' => $reservationToken,
                'subscription_reference' => $context->subscriptionReference,
                'order_reference' => $context->orderReference,
                'context_id' => $context->fingerprint(),
                'amount' => $context->amount,
                'currency' => strtoupper($context->currency),
                'attempt' => $context->attempt,
                'mode' => $context->mode(),
                'merchant_code' => $context->merchantCode(),
                'terminal' => $context->terminal(),
                'signature_key_fingerprint' => $context->signatureKeyFingerprint(),
            ], '', false);

            if (!$added) {
                return false;
            }

            $stored = $this->readAttempt($optionName);

            return is_array($stored)
                && isset($stored['reservation_token'])
                && hash_equals((string) $stored['reservation_token'], $reservationToken);
        }, false);
    }

    public function markSuccessful(
        int|string $subscriptionId,
        RedsysMitRenewalContext $context,
        string $responseCode
    ): void {
        $this->mark($subscriptionId, $context, self::STATUS_SUCCESS, [
            'response_code' => $responseCode,
        ]);
    }

    public function markRejected(
        int|string $subscriptionId,
        RedsysMitRenewalContext $context,
        string $responseCode
    ): void {
        $this->mark($subscriptionId, $context, self::STATUS_REJECTED, [
            'response_code' => $responseCode,
        ]);
    }

    public function markUnknown(
        int|string $subscriptionId,
        RedsysMitRenewalContext $context,
        string $reason
    ): void {
        $this->mark($subscriptionId, $context, self::STATUS_UNKNOWN, [
            'failure_reason' => $reason,
        ]);
    }

    public function markRemoteSuccessNeedsReview(
        int|string $subscriptionId,
        RedsysMitRenewalContext $context,
        string $responseCode,
        string $reason
    ): void {
        $this->mark($subscriptionId, $context, self::STATUS_REMOTE_SUCCESS_NEEDS_REVIEW, [
            'response_code' => $responseCode,
            'failure_reason' => $reason,
        ]);
    }

    public function hasAttempt(int|string $subscriptionId, RedsysMitRenewalContext $context): bool
    {
        return $this->readAttempt($this->optionName($subscriptionId, $context)) !== null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(int|string $subscriptionId, RedsysMitRenewalContext $context): ?array
    {
        return $this->readAttempt($this->optionName($subscriptionId, $context));
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function mark(int|string $subscriptionId, RedsysMitRenewalContext $context, string $status, array $extra): void
    {
        $existing = $this->readAttempt($this->optionName($subscriptionId, $context)) ?? [];

        update_option(
            $this->optionName($subscriptionId, $context),
            array_merge($existing, [
                'status' => $status,
                'completed_at' => time(),
                'subscription_reference' => $context->subscriptionReference,
                'order_reference' => $context->orderReference,
                'context_id' => $context->fingerprint(),
                'amount' => $context->amount,
                'currency' => strtoupper($context->currency),
                'attempt' => $context->attempt,
                'mode' => $context->mode(),
                'merchant_code' => $context->merchantCode(),
                'terminal' => $context->terminal(),
                'signature_key_fingerprint' => $context->signatureKeyFingerprint(),
            ], $extra),
            false
        );
    }

    private function optionName(int|string $subscriptionId, RedsysMitRenewalContext $context): string
    {
        return self::OPTION_PREFIX . hash('sha256', implode('|', [
            $this->normalizeSubscriptionId($subscriptionId),
            $context->fingerprint(),
            $context->orderReference,
        ]));
    }

    /**
     * @phpstan-impure
     * @return array<string, mixed>|null
     */
    private function readAttempt(string $optionName): ?array
    {
        $attempt = get_option($optionName, null);

        return is_array($attempt) ? $attempt : null;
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
