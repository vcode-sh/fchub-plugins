<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysAdvisoryLock;

final class RedsysRefundAttemptLedger
{
    private const OPTION_PREFIX = 'fchub_redsys_refund_attempt_';
    private const LOCK_NAMESPACE = 'rfl';
    private const LOCK_OPTION_PREFIX = 'fchub_redsys_refund_ledger_lock_';
    private const STATUS_PENDING = 'pending';
    private const STATUS_SUCCESS = 'success';
    private const STATUS_REJECTED = 'rejected';
    private const STATUS_UNKNOWN = 'unknown';

    public function __construct(
        private readonly int $pendingTtl = 900
    ) {
        if ($this->pendingTtl <= 0) {
            throw new \InvalidArgumentException('Redsys refund attempt ledger TTL must be positive.');
        }
    }

    public function reserve(
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        ?int $remainingRefundableAmount = null
    ): bool {
        $optionName = $this->optionName(
            $transaction,
            $context,
            $amount,
            $currency,
            $authorisationCode,
            $remainingRefundableAmount
        );
        $lockName = RedsysAdvisoryLock::buildLockName(self::LOCK_NAMESPACE, $optionName);
        $lockOption = self::LOCK_OPTION_PREFIX . hash('sha256', $optionName);

        return RedsysAdvisoryLock::withLock($lockName, $lockOption, 30, 2, function () use (
            $optionName,
            $context,
            $amount,
            $currency
        ): bool {
            $existing = $this->readAttempt($optionName);

            if ($existing !== null && !$this->canReplace($existing)) {
                return false;
            }

            if ($existing !== null && !$this->deleteIfUnchanged($optionName, $existing)) {
                return false;
            }

            $reservationToken = bin2hex(random_bytes(16));
            $now = time();
            $added = add_option($optionName, [
                'status' => self::STATUS_PENDING,
                'reserved_at' => $now,
                'expires_at' => $now + $this->pendingTtl,
                'reservation_token' => $reservationToken,
                'amount' => $amount,
                'currency' => strtoupper(trim($currency)),
                'order_reference' => $context->orderReference(),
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
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        string $responseCode,
        ?int $remainingRefundableAmount = null
    ): void {
        update_option(
            $this->optionName(
                $transaction,
                $context,
                $amount,
                $currency,
                $authorisationCode,
                $remainingRefundableAmount
            ),
            [
                'status' => self::STATUS_SUCCESS,
                'completed_at' => time(),
                'amount' => $amount,
                'currency' => strtoupper(trim($currency)),
                'order_reference' => $context->orderReference(),
                'response_code' => $responseCode,
            ],
            false
        );
    }

    public function markRejected(
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        string $responseCode,
        ?int $remainingRefundableAmount = null
    ): void {
        update_option(
            $this->optionName(
                $transaction,
                $context,
                $amount,
                $currency,
                $authorisationCode,
                $remainingRefundableAmount
            ),
            [
                'status' => self::STATUS_REJECTED,
                'completed_at' => time(),
                'amount' => $amount,
                'currency' => strtoupper(trim($currency)),
                'order_reference' => $context->orderReference(),
                'response_code' => $responseCode,
            ],
            false
        );
    }

    public function markUnknown(
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        string $reason,
        ?int $remainingRefundableAmount = null
    ): void {
        update_option(
            $this->optionName(
                $transaction,
                $context,
                $amount,
                $currency,
                $authorisationCode,
                $remainingRefundableAmount
            ),
            [
                'status' => self::STATUS_UNKNOWN,
                'completed_at' => time(),
                'amount' => $amount,
                'currency' => strtoupper(trim($currency)),
                'order_reference' => $context->orderReference(),
                'failure_reason' => $reason,
            ],
            false
        );
    }

    public function releasePending(
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        ?int $remainingRefundableAmount = null
    ): void {
        $optionName = $this->optionName(
            $transaction,
            $context,
            $amount,
            $currency,
            $authorisationCode,
            $remainingRefundableAmount
        );
        $lockName = RedsysAdvisoryLock::buildLockName(self::LOCK_NAMESPACE, $optionName);
        $lockOption = self::LOCK_OPTION_PREFIX . hash('sha256', $optionName);

        RedsysAdvisoryLock::withLock($lockName, $lockOption, 30, 2, function () use ($optionName): void {
            $existing = $this->readAttempt($optionName);

            if ($existing !== null && ($existing['status'] ?? '') === self::STATUS_PENDING) {
                $this->deleteIfUnchanged($optionName, $existing);
            }
        });
    }

    public function hasBlockingAttempt(
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        ?int $remainingRefundableAmount = null
    ): bool {
        $existing = $this->readAttempt($this->optionName(
            $transaction,
            $context,
            $amount,
            $currency,
            $authorisationCode,
            $remainingRefundableAmount
        ));

        return $existing !== null && !$this->canReplace($existing);
    }

    /**
     * @param array<string, mixed> $attempt
     */
    private function canReplace(array $attempt): bool
    {
        $status = (string) ($attempt['status'] ?? '');
        if ($status === self::STATUS_REJECTED) {
            return true;
        }

        if ($status === self::STATUS_PENDING && (int) ($attempt['expires_at'] ?? 0) <= time()) {
            return true;
        }

        return false;
    }

    private function optionName(
        object $transaction,
        RedsysRefundContext $context,
        int $amount,
        string $currency,
        string $authorisationCode,
        ?int $remainingRefundableAmount = null
    ): string {
        return self::OPTION_PREFIX . hash('sha256', implode('|', [
            $this->transactionIdentity($transaction),
            $context->orderReference(),
            $context->mode(),
            $context->merchantCode(),
            $context->terminal(),
            (string) $amount,
            strtoupper(trim($currency)),
            trim($authorisationCode),
            $remainingRefundableAmount !== null ? 'rem:' . $remainingRefundableAmount : 'rem:unknown',
        ]));
    }

    private function transactionIdentity(object $transaction): string
    {
        $uuid = trim(ObjectAccess::getString($transaction, 'uuid'));
        if ($uuid !== '') {
            return 'uuid:' . $uuid;
        }

        $id = ObjectAccess::getInt($transaction, 'id');
        if ($id > 0) {
            return 'id:' . $id;
        }

        $chargeId = trim(ObjectAccess::getString($transaction, 'vendor_charge_id'));
        if ($chargeId !== '') {
            return 'charge:' . strtoupper($chargeId);
        }

        throw new \InvalidArgumentException('Redsys refund transaction identity is required.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readAttempt(string $optionName): ?array
    {
        $attempt = get_option($optionName, null);

        return is_array($attempt) ? $attempt : null;
    }

    /**
     * @param array<string, mixed> $expected
     */
    private function deleteIfUnchanged(string $optionName, array $expected): bool
    {
        $current = $this->readAttempt($optionName);
        if ($current === null) {
            return true;
        }

        if (
            (string) ($current['status'] ?? '') !== (string) ($expected['status'] ?? '')
            || (int) ($current['reserved_at'] ?? 0) !== (int) ($expected['reserved_at'] ?? 0)
            || (int) ($current['expires_at'] ?? 0) !== (int) ($expected['expires_at'] ?? 0)
            || (int) ($current['completed_at'] ?? 0) !== (int) ($expected['completed_at'] ?? 0)
            || !hash_equals(
                (string) ($expected['reservation_token'] ?? ''),
                (string) ($current['reservation_token'] ?? '')
            )
        ) {
            return false;
        }

        return delete_option($optionName);
    }
}
