<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use Closure;
use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Redirect\RedsysOrderReference;
use FChubRedsys\Rest\RedsysRefundAuthorisationCode;
use FChubRedsys\Rest\RedsysRefundRequest;
use FChubRedsys\Rest\RedsysRefundService;
use FChubRedsys\Rest\RedsysRestException;
use FChubRedsys\Rest\RedsysRestResponseException;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysRefundProcessor
{
    /** @var Closure(RedsysRefundContext): RedsysRefundService */
    private readonly Closure $buildRefundService;
    private readonly RedsysRefundAttemptLock $refundLock;
    private readonly RedsysRefundAttemptLedger $refundLedger;

    public function __construct(
        private readonly RedsysSettings $settings,
        callable $buildRefundService,
        ?RedsysRefundAttemptLock $refundLock = null,
        ?RedsysRefundAttemptLedger $refundLedger = null
    ) {
        $this->buildRefundService = $buildRefundService instanceof Closure
            ? $buildRefundService
            : Closure::fromCallable($buildRefundService);
        $this->refundLock = $refundLock ?? new RedsysRefundAttemptLock();
        $this->refundLedger = $refundLedger ?? new RedsysRefundAttemptLedger();
    }

    /**
     * @param mixed $transaction
     * @param mixed $amount
     * @return \WP_Error|null
     */
    public function process($transaction, $amount)
    {
        if ($this->settings->get('enable_refunds') !== 'yes') {
            return new \WP_Error(
                'fchub_redsys_refund_disabled',
                __('Redsys refunds are not enabled for this gateway configuration.', 'fchub-redsys')
            );
        }

        if (!is_object($transaction)) {
            return new \WP_Error(
                'fchub_redsys_refund_error',
                __('Transaction context is required to process a Redsys refund.', 'fchub-redsys')
            );
        }

        try {
            $refundAmount = $this->normalizeRefundAmount($amount);
        } catch (\InvalidArgumentException $exception) {
            return new \WP_Error(
                'fchub_redsys_refund_error',
                $exception->getMessage()
            );
        }

        $currency = ObjectAccess::getString($transaction, 'currency', '');
        if ($currency === '') {
            return new \WP_Error(
                'fchub_redsys_refund_error',
                __('Transaction currency is required to process a Redsys refund.', 'fchub-redsys')
            );
        }

        if (RedsysCurrencyMap::isZeroDecimal($currency) && $refundAmount % 100 !== 0) {
            return new \WP_Error(
                'fchub_redsys_refund_error',
                __('Refund amount must use the smallest whole unit of the transaction currency.', 'fchub-redsys')
            );
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        $rawAuthorisationCode = isset($meta[Constants::META_AUTH_CODE])
            ? sanitize_text_field((string) $meta[Constants::META_AUTH_CODE])
            : null;
        try {
            $authorisationCode = RedsysRefundAuthorisationCode::normalizeOptional($rawAuthorisationCode);
        } catch (\InvalidArgumentException) {
            $authorisationCode = null;
        }
        $ledgerAuthorisationCode = $authorisationCode ?? '';

        if (!$this->refundLock->acquire($transaction)) {
            return new \WP_Error(
                'fchub_redsys_refund_error',
                __('A Redsys refund is already being processed for this transaction.', 'fchub-redsys')
            );
        }

        $remainingRefundableAmount = null;
        $ledgerReserved = false;

        try {
            $remainingRefundableAmount = $this->resolveRemainingRefundableAmount($transaction);
            $this->assertRefundAmountWithinRemainingBalance($remainingRefundableAmount, $refundAmount);
            $refundContext = $this->resolveRefundContext($transaction);
            $wireAmount = RedsysCurrencyMap::toWireAmount($refundAmount, $currency);
            $request = new RedsysRefundRequest($refundContext->orderReference(), $wireAmount, $currency, $authorisationCode);

            if (
                !$this->refundLedger->reserve(
                    $transaction,
                    $refundContext,
                    $refundAmount,
                    $currency,
                    $ledgerAuthorisationCode,
                    $remainingRefundableAmount
                )
            ) {
                return new \WP_Error(
                    'fchub_redsys_refund_error',
                    __('A matching Redsys refund attempt is already pending or has already succeeded.', 'fchub-redsys')
                );
            }

            $ledgerReserved = true;
            $refundService = $this->buildRefundService;
            $result = $refundService($refundContext)->refund($request);

            if (!$result->isSuccessful()) {
                $this->refundLedger->markRejected(
                    $transaction,
                    $refundContext,
                    $refundAmount,
                    $currency,
                    $ledgerAuthorisationCode,
                    $result->responseCode(),
                    $remainingRefundableAmount
                );

                return new \WP_Error(
                    'fchub_redsys_refund_error',
                    sprintf(
                        /* translators: 1: Redsys refund response code, 2: Human-readable Redsys response description. */
                        __('Redsys refund was rejected (%1$s): %2$s', 'fchub-redsys'),
                        $result->responseCode(),
                        RedsysResponseCodes::describe($result->responseCode())
                    )
                );
            }

            $this->refundLedger->markSuccessful(
                $transaction,
                $refundContext,
                $refundAmount,
                $currency,
                $ledgerAuthorisationCode,
                $result->responseCode(),
                $remainingRefundableAmount
            );

            return null;
        } catch (\InvalidArgumentException $exception) {
            if ($ledgerReserved && isset($refundContext)) {
                $this->refundLedger->releasePending(
                    $transaction,
                    $refundContext,
                    $refundAmount,
                    $currency,
                    $ledgerAuthorisationCode,
                    $remainingRefundableAmount
                );
            }

            return new \WP_Error(
                'fchub_redsys_refund_error',
                $exception->getMessage()
            );
        } catch (RedsysRestResponseException $exception) {
            $errorCode = $exception->errorCode();

            if ($errorCode !== null) {
                if ($ledgerReserved && isset($refundContext)) {
                    $this->refundLedger->markRejected(
                        $transaction,
                        $refundContext,
                        $refundAmount,
                        $currency,
                        $ledgerAuthorisationCode,
                        $errorCode,
                        $remainingRefundableAmount
                    );
                }

                return new \WP_Error(
                    'fchub_redsys_refund_error',
                    RedsysResponseCodes::describe($errorCode)
                );
            }

            if ($ledgerReserved && isset($refundContext)) {
                $this->refundLedger->markUnknown(
                    $transaction,
                    $refundContext,
                    $refundAmount,
                    $currency,
                    $ledgerAuthorisationCode,
                    $exception->getMessage(),
                    $remainingRefundableAmount
                );
            }

            return new \WP_Error(
                'fchub_redsys_refund_unknown',
                __(
                    'Redsys refund outcome is unknown. Review the transaction in Redsys before retrying.',
                    'fchub-redsys'
                )
            );
        } catch (RedsysRestException $exception) {
            if ($ledgerReserved && isset($refundContext)) {
                $this->refundLedger->markUnknown(
                    $transaction,
                    $refundContext,
                    $refundAmount,
                    $currency,
                    $ledgerAuthorisationCode,
                    $exception->getMessage(),
                    $remainingRefundableAmount
                );
            }

            return new \WP_Error(
                'fchub_redsys_refund_unknown',
                __(
                    'Redsys refund outcome is unknown. Review the transaction in Redsys before retrying.',
                    'fchub-redsys'
                )
            );
        } finally {
            $this->refundLock->release($transaction);
        }
    }

    private function normalizeRefundAmount(mixed $amount): int
    {
        if (is_int($amount)) {
            $normalized = $amount;
        } elseif (is_string($amount) && preg_match('/^\d+$/', trim($amount)) === 1) {
            $normalized = (int) trim($amount);
        } else {
            throw new \InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                __('Refund amount must be a positive integer in minor units.', 'fchub-redsys')
            );
        }

        if ($normalized <= 0) {
            throw new \InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                __('Refund amount is required.', 'fchub-redsys')
            );
        }

        return $normalized;
    }

    private function assertRefundAmountWithinRemainingBalance(?int $remaining, int $amount): void
    {
        if ($remaining === null || $amount <= $remaining) {
            return;
        }

        throw new \InvalidArgumentException(
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
            __('Refund amount exceeds the remaining refundable amount.', 'fchub-redsys')
        );
    }

    private function resolveRemainingRefundableAmount(object $transaction): ?int
    {
        if (method_exists($transaction, 'getMaxRefundableAmount')) {
            return max(0, (int) $transaction->getMaxRefundableAmount());
        }

        $total = ObjectAccess::getInt($transaction, 'total', 0);
        if ($total <= 0) {
            return null;
        }

        return max(0, $total - (int) (ObjectAccess::getArray($transaction, 'meta')['refunded_total'] ?? 0));
    }

    private function resolveRefundContext(object $transaction): RedsysRefundContext
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $order = ObjectAccess::get($transaction, 'order');
        $orderConfig = is_object($order) ? ObjectAccess::getArray($order, 'config') : [];
        $transactionSnapshot = $this->readSnapshot($meta[Constants::META_NOTIFICATION_SNAPSHOT] ?? null);
        $orderSnapshot = $this->readSnapshot($orderConfig[Constants::CONFIG_NOTIFICATION_SNAPSHOT] ?? null);

        $trackedOrderReference = $this->resolveConsistentOrderReference(
            $meta[Constants::META_ORDER_REFERENCE] ?? null,
            $orderConfig[Constants::CONFIG_ORDER_REFERENCE] ?? null
        );
        $vendorChargeId = $this->normalizeOrderReference(
            (string) ObjectAccess::get($transaction, 'vendor_charge_id', ''),
            __('confirmed Redsys transaction reference', 'fchub-redsys')
        );

        if ($vendorChargeId === '') {
            throw new \InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                __('Payment has not been confirmed yet. Cannot refund.', 'fchub-redsys')
            );
        }

        if ($trackedOrderReference !== '' && $trackedOrderReference !== $vendorChargeId) {
            throw new \InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                __('Stored Redsys refund context does not match the confirmed transaction reference.', 'fchub-redsys')
            );
        }

        if ($this->hasTrackedRefundContext($meta, $orderConfig)) {
            $orderReference = $trackedOrderReference !== '' ? $trackedOrderReference : $vendorChargeId;

            $mode = $this->resolveConsistentMode(
                $meta[Constants::META_PAYMENT_MODE] ?? null,
                $orderConfig[Constants::CONFIG_PAYMENT_MODE] ?? null
            );
            if ($mode === '') {
                throw new \InvalidArgumentException(
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                    __('Stored Redsys refund context is incomplete. Missing the original payment mode.', 'fchub-redsys')
                );
            }

            $merchantCode = $this->resolveConsistentNumericIdentifierCandidates(
                [
                    $meta[Constants::META_MERCHANT_CODE] ?? null,
                    $orderConfig[Constants::CONFIG_MERCHANT_CODE] ?? null,
                    $this->readSnapshotField($transactionSnapshot, ['Ds_MerchantCode', 'DS_MERCHANTCODE']),
                    $this->readSnapshotField($orderSnapshot, ['Ds_MerchantCode', 'DS_MERCHANTCODE']),
                ],
                __('merchant code', 'fchub-redsys'),
                9
            );
            if ($merchantCode === '') {
                throw new \InvalidArgumentException(
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                    __('Stored Redsys refund context is incomplete. Missing the original merchant code.', 'fchub-redsys')
                );
            }

            $terminal = $this->resolveConsistentNumericIdentifierCandidates(
                [
                    $meta[Constants::META_TERMINAL] ?? null,
                    $orderConfig[Constants::CONFIG_TERMINAL] ?? null,
                    $this->readSnapshotField($transactionSnapshot, ['Ds_Terminal', 'DS_TERMINAL']),
                    $this->readSnapshotField($orderSnapshot, ['Ds_Terminal', 'DS_TERMINAL']),
                ],
                __('terminal', 'fchub-redsys'),
                3
            );
            if ($terminal === '') {
                throw new \InvalidArgumentException(
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                    __('Stored Redsys refund context is incomplete. Missing the original terminal.', 'fchub-redsys')
                );
            }

            $metaGatewayContext = is_array($meta[Constants::META_GATEWAY_CONTEXT] ?? null)
                ? $meta[Constants::META_GATEWAY_CONTEXT]
                : [];
            $orderGatewayContext = is_array($orderConfig[Constants::CONFIG_GATEWAY_CONTEXT] ?? null)
                ? $orderConfig[Constants::CONFIG_GATEWAY_CONTEXT]
                : [];

            $signatureKeyFingerprint = $this->resolveConsistentFingerprintCandidates([
                $meta[Constants::META_SIGNATURE_KEY_FINGERPRINT] ?? null,
                $orderConfig[Constants::CONFIG_SIGNATURE_KEY_FINGERPRINT] ?? null,
                $metaGatewayContext['signature_key_fingerprint'] ?? null,
                $orderGatewayContext['signature_key_fingerprint'] ?? null,
            ]);

            $currentSignatureFingerprint = $this->signatureKeyFingerprint(
                $this->settings->getSignatureKeyForMode($mode)
            );
            $currentMerchantMatches = $this->sameNumericIdentifier(
                $merchantCode,
                $this->settings->getMerchantCodeForMode($mode)
            );
            $currentTerminalMatches = $this->sameNumericIdentifier(
                $terminal,
                $this->settings->getTerminalForMode($mode)
            );

            if ($signatureKeyFingerprint === '') {
                if (!$currentMerchantMatches || !$currentTerminalMatches) {
                    throw new \InvalidArgumentException(
                        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                        __('Stored Redsys refund context is incomplete. Missing the original signature key fingerprint.', 'fchub-redsys')
                    );
                }
            } elseif (!hash_equals($signatureKeyFingerprint, $currentSignatureFingerprint)) {
                throw new \InvalidArgumentException(
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                    __('Stored Redsys refund context signature key no longer matches the current gateway configuration.', 'fchub-redsys')
                );
            }

            return new RedsysRefundContext(
                $orderReference,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKeyFingerprint !== '' ? $signatureKeyFingerprint : null
            );
        }

        throw new \InvalidArgumentException(
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
            __('Stored Redsys refund context is incomplete. Missing the original merchant code and terminal.', 'fchub-redsys')
        );
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $orderConfig
     */
    private function hasTrackedRefundContext(array $meta, array $orderConfig): bool
    {
        $trackedValues = [
            trim((string) ($meta[Constants::META_ORDER_REFERENCE] ?? '')),
            trim((string) ($orderConfig[Constants::CONFIG_ORDER_REFERENCE] ?? '')),
            trim((string) ($meta[Constants::META_MERCHANT_CODE] ?? '')),
            trim((string) ($orderConfig[Constants::CONFIG_MERCHANT_CODE] ?? '')),
            trim((string) ($meta[Constants::META_TERMINAL] ?? '')),
            trim((string) ($orderConfig[Constants::CONFIG_TERMINAL] ?? '')),
        ];

        foreach ($trackedValues as $value) {
            if ($value !== '') {
                return true;
            }
        }

        return false;
    }

    private function resolveConsistentOrderReference(mixed $transactionValue, mixed $orderValue): string
    {
        return $this->resolveConsistentValue(
            $transactionValue,
            $orderValue,
            fn (mixed $value): string => $this->normalizeOrderReference(
                (string) $value,
                __('stored Redsys order reference', 'fchub-redsys')
            ),
            __('Stored Redsys refund context contains conflicting order references.', 'fchub-redsys')
        );
    }

    private function resolveConsistentMode(mixed $transactionValue, mixed $orderValue): string
    {
        return $this->resolveConsistentValue(
            $transactionValue,
            $orderValue,
            function (mixed $value): string {
                $value = trim((string) $value);
                if ($value === '') {
                    return '';
                }

                return $this->settings->normalizeMode($value);
            },
            __('Stored Redsys refund context contains conflicting payment modes.', 'fchub-redsys')
        );
    }

    /**
     * @param array<int, mixed> $candidates
     */
    private function resolveConsistentNumericIdentifierCandidates(
        array $candidates,
        string $fieldLabel,
        int $maxDigits
    ): string {
        $valuesByIdentifier = [];

        foreach ($candidates as $value) {
            $rawValue = trim((string) $value);
            if ($rawValue === '') {
                continue;
            }

            if (preg_match('/^\d+$/', $rawValue) !== 1) {
                throw new \InvalidArgumentException(
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Localised exception message, not direct output.
                    sprintf(
                        /* translators: %s: Human-readable Redsys refund context field label. */
                        __('Stored Redsys refund context contains an invalid %s.', 'fchub-redsys'),
                        $fieldLabel
                    )
                    // phpcs:enable
                );
            }

            $identifier = $this->normalizeNumericIdentifier($rawValue);
            if (strlen($identifier) > $maxDigits) {
                throw new \InvalidArgumentException(
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Localised exception message, not direct output.
                    sprintf(
                        /* translators: %s: Human-readable Redsys refund context field label. */
                        __('Stored Redsys refund context contains an invalid %s.', 'fchub-redsys'),
                        $fieldLabel
                    )
                    // phpcs:enable
                );
            }

            if (!array_key_exists($identifier, $valuesByIdentifier)) {
                $valuesByIdentifier[$identifier] = strlen($rawValue) <= $maxDigits ? $rawValue : $identifier;
            }
        }

        if (count($valuesByIdentifier) > 1) {
            throw new \InvalidArgumentException(
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Localised exception message, not direct output.
                sprintf(
                    /* translators: %s: Human-readable Redsys refund context field label. */
                    __('Stored Redsys refund context contains conflicting %s values.', 'fchub-redsys'),
                    $fieldLabel
                )
                // phpcs:enable
            );
        }

        $identifier = array_key_first($valuesByIdentifier);

        return $identifier === null ? '' : $valuesByIdentifier[$identifier];
    }

    /**
     * @param mixed $snapshot
     * @return array<string, mixed>
     */
    private function readSnapshot(mixed $snapshot): array
    {
        return is_array($snapshot) ? $snapshot : [];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param array<int, string> $keys
     */
    private function readSnapshotField(array $snapshot, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $snapshot)) {
                continue;
            }

            $value = trim((string) $snapshot[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function normalizeOrderReference(string $value, string $label): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (!RedsysOrderReference::isValid($value)) {
            throw new \InvalidArgumentException(
                // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Localised exception message, not direct output.
                sprintf(
                    /* translators: %s: Human-readable Redsys refund context field label. */
                    __('Stored Redsys refund context contains an invalid %s.', 'fchub-redsys'),
                    $label
                )
                // phpcs:enable
            );
        }

        return $value;
    }

    /**
     * @param callable(mixed): string $normalize
     */
    private function resolveConsistentValue(
        mixed $transactionValue,
        mixed $orderValue,
        callable $normalize,
        string $conflictMessage
    ): string {
        $values = [];

        foreach ([$transactionValue, $orderValue] as $value) {
            $normalized = $normalize($value);
            if ($normalized === '') {
                continue;
            }

            $values[$normalized] = true;
        }

        if (count($values) > 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
            throw new \InvalidArgumentException($conflictMessage);
        }

        return array_key_first($values) ?? '';
    }

    private function normalizeNumericIdentifier(string $value): string
    {
        $normalized = ltrim(trim($value), '0');

        return $normalized === '' ? '0' : $normalized;
    }

    /**
     * @param array<int, mixed> $candidates
     */
    private function resolveConsistentFingerprintCandidates(array $candidates): string
    {
        $values = [];

        foreach ($candidates as $value) {
            $normalized = $this->normalizeSignatureKeyFingerprint((string) $value);
            if ($normalized === '') {
                continue;
            }

            $values[$normalized] = true;
        }

        if (count($values) > 1) {
            throw new \InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                __('Stored Redsys refund context contains conflicting signature key fingerprints.', 'fchub-redsys')
            );
        }

        return array_key_first($values) ?? '';
    }

    private function normalizeSignatureKeyFingerprint(string $value): string
    {
        $value = strtolower(trim($value));

        if ($value === '') {
            return '';
        }

        if (preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
            throw new \InvalidArgumentException(
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message only.
                __('Stored Redsys refund context contains an invalid signature key fingerprint.', 'fchub-redsys')
            );
        }

        return $value;
    }

    private function signatureKeyFingerprint(string $signatureKey): string
    {
        return hash('sha256', trim($signatureKey));
    }

    private function sameNumericIdentifier(string $left, string $right): bool
    {
        $left = trim($left);
        $right = trim($right);

        if (
            $left === ''
            || $right === ''
            || preg_match('/^\d+$/', $left) !== 1
            || preg_match('/^\d+$/', $right) !== 1
        ) {
            return false;
        }

        return $this->normalizeNumericIdentifier($left) === $this->normalizeNumericIdentifier($right);
    }
}
