<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Helpers\Status;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysSignedResponseContextResolver
{
    private readonly RedsysSettings $settings;

    private readonly RedsysGatewayLogger $logger;

    private readonly RedsysNotificationService $notificationService;

    private readonly RedsysTransactionLocator $locator;

    public function __construct(
        RedsysSettings $settings,
        ?RedsysGatewayLogger $logger = null,
        ?RedsysNotificationService $notificationService = null,
        ?RedsysTransactionLocator $locator = null
    ) {
        $this->settings = $settings;
        $this->logger = $logger ?? new RedsysGatewayLogger();
        $this->notificationService = $notificationService ?? new RedsysNotificationService($settings);
        $this->locator = $locator ?? new RedsysTransactionLocator();
    }

    /**
     * @param array<string, mixed> $request
     */
    public function resolve(array $request, ?object $expectedTransaction = null): RedsysSignedResponseContext
    {
        if (is_object($expectedTransaction)) {
            return $this->resolveExpectedTransactionContext($request, $expectedTransaction);
        }

        $payload = $this->decodeVerifiedPayloadWithoutTransaction($request);
        $transaction = $this->notificationService->findTransaction($payload);

        if (!is_object($transaction)) {
            $this->throwInvalidSignedResponse();
        }
        $payload = $this->notificationService->decodeAndVerify(
            $request,
            $this->notificationService->resolveStoredPaymentMode($transaction)
        );
        $isPostSettlementNotification = $this->assertSupportedTransactionType($transaction, $payload);
        $this->assertPayloadMatchesExpectedTransaction($payload, $transaction, $isPostSettlementNotification);
        $this->assertMerchantContextMatches($transaction, $payload);

        $responseCode = $this->readPayloadString($payload, ['Ds_Response', 'DS_RESPONSE']);

        $this->assertAmountsMatch($transaction, $payload, $isPostSettlementNotification);
        $this->assertCurrenciesMatch($transaction, $payload);

        return new RedsysSignedResponseContext($transaction, $payload, $responseCode);
    }

    /**
     * @param array<string, mixed> $request
     */
    public function hasSignedResultEnvelope(array $request): bool
    {
        foreach (['Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature'] as $field) {
            if (!isset($request[$field]) || $request[$field] === '') {
                return false;
            }
        }

        return true;
    }

    public function resolveExpectedBrowserReturnTransaction(string $requestedHash): ?object
    {
        $requestedHash = trim($requestedHash);
        if ($requestedHash === '') {
            return null;
        }

        return $this->locator->findByCurrentTransactionUuid($requestedHash)
            ?? $this->locator->findByStoredTransactionUuid($requestedHash);
    }

    /**
     * @param array<string, mixed> $request
     */
    private function resolveExpectedTransactionContext(
        array $request,
        object $expectedTransaction
    ): RedsysSignedResponseContext {
        $payload = $this->notificationService->decodeAndVerify(
            $request,
            $this->notificationService->resolveStoredPaymentMode($expectedTransaction)
        );

        $isPostSettlementNotification = $this->assertSupportedTransactionType($expectedTransaction, $payload);
        $this->assertPayloadMatchesExpectedTransaction($payload, $expectedTransaction, $isPostSettlementNotification);
        $this->assertMerchantContextMatches($expectedTransaction, $payload);

        $responseCode = $this->readPayloadString($payload, ['Ds_Response', 'DS_RESPONSE']);

        $this->assertAmountsMatch($expectedTransaction, $payload, $isPostSettlementNotification);
        $this->assertCurrenciesMatch($expectedTransaction, $payload);

        return new RedsysSignedResponseContext($expectedTransaction, $payload, $responseCode);
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function decodeVerifiedPayloadWithoutTransaction(array $request): array
    {
        $currentMode = $this->settings->getMode();
        $modes = array_values(array_unique([
            $currentMode,
            $currentMode === 'live' ? 'test' : 'live',
        ]));

        foreach ($modes as $mode) {
            if (trim($this->settings->getSignatureKeyForMode($mode)) === '') {
                continue;
            }

            try {
                return $this->notificationService->decodeAndVerify($request, $mode);
            } catch (RedsysNotificationException $exception) {
                if ($exception->getMessage() !== 'Invalid signature.') {
                    throw $exception;
                }
            }
        }

        $this->throwInvalidSignedResponse();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertAmountsMatch(object $transaction, array $payload, bool $isRefundNotification = false): void
    {
        $amount = $this->readIntegerPayloadField($payload, ['Ds_Amount', 'DS_AMOUNT']);
        $currency = ObjectAccess::getString($transaction, 'currency', 'EUR');
        $expectedAmount = RedsysCurrencyMap::toWireAmount(ObjectAccess::getInt($transaction, 'total'), $currency);
        if ($isRefundNotification) {
            if ($amount > 0 && $amount <= $expectedAmount) {
                return;
            }
        } elseif ($amount === $expectedAmount) {
            return;
        }

        $this->logger->log(
            __('Redsys amount mismatch', Constants::TEXT_DOMAIN),
            sprintf(
                'Expected %1$d but received %2$d for transaction %3$s.',
                $expectedAmount,
                $amount,
                ObjectAccess::getString($transaction, 'uuid')
            ),
            $transaction
        );

        throw new RedsysNotificationException('Amount mismatch', 400);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertCurrenciesMatch(object $transaction, array $payload): void
    {
        $currency = $this->readPayloadString($payload, ['Ds_Currency', 'DS_CURRENCY']);
        $expectedCurrency = RedsysCurrencyMap::toNumericIso(ObjectAccess::getString($transaction, 'currency', 'EUR'));

        if ($this->sameNumericIdentifier($currency, $expectedCurrency)) {
            return;
        }

        $this->logger->log(
            __('Redsys currency mismatch', Constants::TEXT_DOMAIN),
            sprintf(
                'Expected %1$s but received %2$s for transaction %3$s.',
                $expectedCurrency,
                $currency,
                ObjectAccess::getString($transaction, 'uuid')
            ),
            $transaction
        );

        throw new RedsysNotificationException('Currency mismatch', 400);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertPayloadMatchesExpectedTransaction(
        array $payload,
        object $expectedTransaction,
        bool $allowMissingMerchantData = false
    ): void {
        $merchantData = $this->readPayloadString($payload, [
            'Ds_MerchantData',
            'DS_MERCHANTDATA',
            'DS_MERCHANT_MERCHANTDATA',
        ], true);
        $currentTransactionUuid = ObjectAccess::getString($expectedTransaction, 'uuid');
        $storedTransactionUuid = $this->resolveStoredTransactionUuid($expectedTransaction);
        $merchantDataMatches = $merchantData !== ''
            && (
                $merchantData === $currentTransactionUuid
                || ($storedTransactionUuid !== '' && $merchantData === $storedTransactionUuid)
            );

        if (
            $merchantData !== ''
            && $merchantData !== $currentTransactionUuid
            && ($storedTransactionUuid === '' || $merchantData !== $storedTransactionUuid)
        ) {
            $this->throwInvalidSignedResponse();
        }

        if ($currentTransactionUuid !== '' && !$merchantDataMatches && !($allowMissingMerchantData && $merchantData === '')) {
            $this->throwInvalidSignedResponse();
        }

        $payloadOrderReference = strtoupper($this->readPayloadString($payload, [
            'Ds_Order',
            'DS_ORDER',
            'DS_MERCHANT_ORDER',
        ]));
        $expectedOrderReference = $this->resolveExpectedOrderReference($expectedTransaction);

        if ($payloadOrderReference === '') {
            $this->throwInvalidSignedResponse();
        }

        if ($expectedOrderReference === '') {
            if (!$merchantDataMatches) {
                $this->throwInvalidSignedResponse();
            }

            return;
        }

        if ($payloadOrderReference !== $expectedOrderReference) {
            if (
                !$allowMissingMerchantData
                && !$this->isTransactionFinalized($expectedTransaction)
                && in_array($payloadOrderReference, $this->resolveIssuedOrderReferences($expectedTransaction), true)
            ) {
                return;
            }

            $this->throwInvalidSignedResponse();
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertMerchantContextMatches(object $transaction, array $payload): void
    {
        $mode = $this->notificationService->resolveStoredPaymentMode($transaction);
        $expectedMerchantCode = $this->resolveExpectedMerchantCode($transaction, $mode);
        $expectedTerminal = $this->resolveExpectedTerminal($transaction, $mode);
        $payloadMerchantCode = $this->readPayloadString($payload, ['Ds_MerchantCode', 'DS_MERCHANTCODE']);
        $payloadTerminal = $this->readPayloadString($payload, ['Ds_Terminal', 'DS_TERMINAL']);

        if ($payloadMerchantCode === '' || $expectedMerchantCode === '') {
            $this->throwInvalidSignedResponse();
        }

        if (!$this->sameNumericIdentifier($payloadMerchantCode, $expectedMerchantCode)) {
            $this->throwInvalidSignedResponse();
        }

        if ($payloadTerminal === '' || $expectedTerminal === '') {
            $this->throwInvalidSignedResponse();
        }

        if (!$this->sameNumericIdentifier($payloadTerminal, $expectedTerminal)) {
            $this->throwInvalidSignedResponse();
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertSupportedTransactionType(object $transaction, array $payload): bool
    {
        $transactionType = $this->readPayloadString($payload, ['Ds_TransactionType', 'DS_TRANSACTIONTYPE']);
        if ($transactionType === '0') {
            return false;
        }

        if (
            in_array($transactionType, ['3', '9'], true)
            && in_array(
                ObjectAccess::getString($transaction, 'status'),
                [Status::TRANSACTION_SUCCEEDED, 'refunded', 'partially_refunded'],
                true
            )
        ) {
            return true;
        }

        $this->throwInvalidSignedResponse();
    }

    private function resolveStoredTransactionUuid(object $transaction): string
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $stored = trim((string) ($meta[Constants::META_TRANSACTION_UUID] ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        return $this->readOrderConfigValue($transaction, Constants::CONFIG_TRANSACTION_UUID);
    }

    private function resolveExpectedOrderReference(object $transaction): string
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $orderReference = strtoupper(trim((string) ($meta[Constants::META_ORDER_REFERENCE] ?? '')));

        if ($orderReference !== '') {
            return $orderReference;
        }

        $vendorChargeId = strtoupper(trim(ObjectAccess::getString($transaction, 'vendor_charge_id')));
        if ($vendorChargeId !== '') {
            return $vendorChargeId;
        }

        $order = ObjectAccess::get($transaction, 'order');

        if (!is_object($order)) {
            return '';
        }

        $config = ObjectAccess::getArray($order, 'config');

        return strtoupper(trim((string) ($config[Constants::CONFIG_ORDER_REFERENCE] ?? '')));
    }

    private function isTransactionFinalized(object $transaction): bool
    {
        if (trim(ObjectAccess::getString($transaction, 'vendor_charge_id')) !== '') {
            return true;
        }

        return in_array(
            ObjectAccess::getString($transaction, 'status'),
            [Status::TRANSACTION_SUCCEEDED, 'refunded', 'partially_refunded'],
            true
        );
    }

    /**
     * @return list<string>
     */
    private function resolveIssuedOrderReferences(object $transaction): array
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $raw = $meta[Constants::META_ISSUED_ORDER_REFERENCES] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $references = [];
        foreach ($raw as $candidate) {
            if (!is_scalar($candidate)) {
                continue;
            }

            $normalized = strtoupper(trim((string) $candidate));
            if ($normalized !== '') {
                $references[] = $normalized;
            }
        }

        return $references;
    }

    private function resolveExpectedMerchantCode(object $transaction, string $mode): string
    {
        return $this->firstNonEmpty([
            (string) (ObjectAccess::getArray($transaction, 'meta')[Constants::META_MERCHANT_CODE] ?? ''),
            $this->readOrderConfigValue($transaction, Constants::CONFIG_MERCHANT_CODE),
            $this->settings->getMerchantCodeForMode($mode),
        ]);
    }

    private function resolveExpectedTerminal(object $transaction, string $mode): string
    {
        return $this->firstNonEmpty([
            (string) (ObjectAccess::getArray($transaction, 'meta')[Constants::META_TERMINAL] ?? ''),
            $this->readOrderConfigValue($transaction, Constants::CONFIG_TERMINAL),
            $this->settings->getTerminalForMode($mode),
        ]);
    }

    private function readOrderConfigValue(object $transaction, string $key): string
    {
        $order = ObjectAccess::get($transaction, 'order');
        if (!is_object($order)) {
            return '';
        }

        return (string) (ObjectAccess::getArray($order, 'config')[$key] ?? '');
    }

    /**
     * @param list<string> $values
     */
    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $value = trim($value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readPayloadString(array $payload, array $keys, bool $urlDecode = false): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];
            if (!is_scalar($value)) {
                $this->throwInvalidSignedResponse();
            }

            $stringValue = (string) $value;
            if ($urlDecode) {
                $stringValue = rawurldecode($stringValue);
            }

            return sanitize_text_field($stringValue);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readIntegerPayloadField(array $payload, array $keys): int
    {
        $value = $this->readPayloadString($payload, $keys);
        if ($value === '' || preg_match('/^\d{1,12}$/', $value) !== 1) {
            $this->throwInvalidSignedResponse();
        }

        return (int) $value;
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

    private function normalizeNumericIdentifier(string $value): string
    {
        $normalized = ltrim(trim($value), '0');

        return $normalized === '' ? '0' : $normalized;
    }

    private function throwInvalidSignedResponse(): never
    {
        throw new RedsysNotificationException('Invalid signed response', 400);
    }
}
