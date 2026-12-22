<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Redirect\RedsysRedirectVerifier;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysNotificationService
{
    private readonly RedsysRedirectVerifier $verifier;

    private readonly RedsysNotificationPayloadReader $payloadReader;

    private readonly RedsysNotificationSnapshotBuilder $snapshotBuilder;

    private readonly RedsysNotificationStoredCredentialExtractor $storedCredentialExtractor;

    private readonly RedsysNotificationAuditSynchronizer $auditSynchronizer;

    private readonly RedsysNotificationTransactionResolver $transactionResolver;

    private readonly RedsysNotificationDuplicateGuard $duplicateGuard;

    private readonly RedsysNotificationStoredModeResolver $storedModeResolver;

    private readonly RedsysGatewayContextBuilder $gatewayContextBuilder;

    private readonly RedsysTransactionIndex $transactionIndex;

    public function __construct(
        private readonly RedsysSettings $settings,
        ?RedsysRedirectVerifier $verifier = null,
        ?RedsysTransactionLocator $locator = null,
        ?RedsysNotificationPayloadReader $payloadReader = null,
        ?RedsysNotificationSnapshotBuilder $snapshotBuilder = null,
        ?RedsysNotificationStoredCredentialExtractor $storedCredentialExtractor = null,
        ?RedsysNotificationAuditSynchronizer $auditSynchronizer = null,
        ?RedsysNotificationTransactionResolver $transactionResolver = null,
        ?RedsysNotificationDuplicateGuard $duplicateGuard = null,
        ?RedsysNotificationStoredModeResolver $storedModeResolver = null,
        ?RedsysGatewayContextBuilder $gatewayContextBuilder = null,
        ?RedsysTransactionIndex $transactionIndex = null
    ) {
        $this->verifier = $verifier ?? new RedsysRedirectVerifier();
        $locator ??= new RedsysTransactionLocator();
        $this->payloadReader = $payloadReader ?? new RedsysNotificationPayloadReader();
        $this->snapshotBuilder = $snapshotBuilder ?? new RedsysNotificationSnapshotBuilder();
        $this->storedCredentialExtractor = $storedCredentialExtractor
            ?? new RedsysNotificationStoredCredentialExtractor($this->payloadReader);
        $this->auditSynchronizer = $auditSynchronizer ?? new RedsysNotificationAuditSynchronizer();
        $this->transactionResolver = $transactionResolver
            ?? new RedsysNotificationTransactionResolver($locator, $this->payloadReader);
        $this->duplicateGuard = $duplicateGuard ?? new RedsysNotificationDuplicateGuard($this->payloadReader);
        $this->storedModeResolver = $storedModeResolver ?? new RedsysNotificationStoredModeResolver($this->settings);
        $this->gatewayContextBuilder = $gatewayContextBuilder ?? new RedsysGatewayContextBuilder();
        $this->transactionIndex = $transactionIndex ?? new RedsysTransactionIndex();
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function peekPayload(array $request): array
    {
        $this->payloadReader->assertRequiredEnvelopeFields($request);

        $payload = RedsysMerchantParameters::decode((string) $request['Ds_MerchantParameters']);
        $this->payloadReader->assertScalarPayloadFields($payload);

        return $payload;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    public function decodeAndVerify(array $request, ?string $mode = null): array
    {
        $this->payloadReader->assertRequiredEnvelopeFields($request);

        if (($request['Ds_SignatureVersion'] ?? '') !== Constants::SIGNATURE_VERSION) {
            throw new RedsysNotificationException('Invalid signature version.', 400);
        }

        $merchantParameters = (string) $request['Ds_MerchantParameters'];
        $signature = (string) $request['Ds_Signature'];

        if (
            !$this->verifier->verify(
                $this->settings->getSignatureKeyForMode($mode),
                $merchantParameters,
                $signature
            )
        ) {
            throw new RedsysNotificationException('Invalid signature.', 400);
        }

        $payload = RedsysMerchantParameters::decode($merchantParameters);
        $this->payloadReader->assertScalarPayloadFields($payload);

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return object|null
     */
    public function findTransaction(array $payload): ?object
    {
        return $this->transactionResolver->resolve($payload);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function enrichTransactionMeta(
        object $transaction,
        array $payload,
        bool $persistStoredCredential = true,
        bool $deferStoredCredential = false,
        bool $syncOrderAudit = true
    ): array {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $receivedAt = gmdate('c');
        $snapshot = $this->snapshotBuilder->build($payload);
        $resolvedMode = $this->resolveStoredPaymentMode($transaction);
        $incomingStoredCredential = $this->storedCredentialExtractor->extract($payload);
        $storedCredential = $persistStoredCredential ? $incomingStoredCredential : null;
        $gatewayContext = $this->gatewayContextBuilder->buildNotificationContext(
            $payload,
            $resolvedMode,
            $receivedAt,
            $this->settings->getSignatureKeyForMode($resolvedMode)
        );

        $orderReference = strtoupper($this->payloadReader->read($payload, [
            'Ds_Order',
            'DS_ORDER',
            'DS_MERCHANT_ORDER',
        ]));
        $previousOrderReference = strtoupper(trim((string) ($meta[Constants::META_ORDER_REFERENCE] ?? '')));
        $sameOrderReference = $previousOrderReference !== '' && $previousOrderReference === $orderReference;

        $authCode = $this->payloadReader->read($payload, ['Ds_AuthorisationCode', 'DS_AUTHORISATIONCODE']);
        $payMethod = $this->payloadReader->read($payload, ['Ds_ProcessedPayMethod', 'DS_PROCESSEDPAYMETHOD']);

        if ($sameOrderReference) {
            if ($authCode === '' && isset($meta[Constants::META_AUTH_CODE])) {
                $authCode = trim((string) $meta[Constants::META_AUTH_CODE]);
            }

            if ($payMethod === '' && isset($meta[Constants::META_PAY_METHOD])) {
                $payMethod = trim((string) $meta[Constants::META_PAY_METHOD]);
            }

            $snapshot = $this->mergeStringMap($meta[Constants::META_NOTIFICATION_SNAPSHOT] ?? null, $snapshot);
            $gatewayContext = $this->mergeStringMap($meta[Constants::META_GATEWAY_CONTEXT] ?? null, $gatewayContext);
        }

        $responseCode = $this->payloadReader->read($payload, ['Ds_Response', 'DS_RESPONSE']);
        $meta[Constants::META_ORDER_REFERENCE] = $orderReference;
        $meta[Constants::META_RESPONSE_CODE] = $responseCode;
        if (
            $orderReference !== ''
            && $responseCode !== ''
            && RedsysResponseCodes::isPaymentAuthorised($responseCode)
            && is_array($meta['redsys_subscription_intent'] ?? null)
        ) {
            $meta['redsys_subscription_intent'][RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] = $orderReference;
        }
        $meta[Constants::META_AUTH_CODE] = $authCode;
        $meta[Constants::META_PAY_METHOD] = $payMethod;
        $meta[Constants::META_NOTIFICATION_RECEIVED_AT] = $receivedAt;
        $meta[Constants::META_NOTIFICATION_SNAPSHOT] = $snapshot;
        $meta[Constants::META_GATEWAY_CONTEXT] = $gatewayContext;
        if (isset($gatewayContext['signature_key_fingerprint'])) {
            $meta[Constants::META_SIGNATURE_KEY_FINGERPRINT] = $gatewayContext['signature_key_fingerprint'];
        }

        if ($storedCredential !== null) {
            $meta[Constants::META_STORED_CREDENTIAL] = $this->persistStoredCredential(
                $transaction,
                $meta,
                $storedCredential,
                $gatewayContext
            );
            unset($meta['redsys_deferred_stored_credential']);
        } elseif (
            $deferStoredCredential
            && !isset($meta[Constants::META_STORED_CREDENTIAL])
            && ($incomingStoredCredential !== null || is_array($meta['redsys_subscription_intent'] ?? null))
        ) {
            $meta['redsys_deferred_stored_credential'] = 'yes';
        } elseif ($persistStoredCredential) {
            unset($meta['redsys_deferred_stored_credential']);
        }

        ObjectAccess::setArray($transaction, 'meta', $meta);
        $this->transactionIndex->remember(
            (string) $meta[Constants::META_ORDER_REFERENCE],
            ObjectAccess::getString($transaction, 'uuid')
        );
        if ($syncOrderAudit) {
            $this->auditSynchronizer->sync($transaction, $snapshot, $gatewayContext, $receivedAt, $storedCredential);
        }

        return $meta;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function isSafeAuthorisedDuplicate(object $transaction, array $payload): bool
    {
        return $this->duplicateGuard->isSafeAuthorisedDuplicate($transaction, $payload);
    }

    public function resolveStoredPaymentMode(?object $transaction): string
    {
        return $this->storedModeResolver->resolve($transaction);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, string> $gatewayContext
     * @return array<string, int|string>
     */
    private function persistStoredCredential(
        object $transaction,
        array $meta,
        \FChubRedsys\Subscription\RedsysStoredCredential $storedCredential,
        array $gatewayContext
    ): array {
        $existing = $meta[Constants::META_STORED_CREDENTIAL] ?? null;
        $binding = $this->transactionCredentialBinding($transaction, $meta, $gatewayContext);

        if (!is_array($existing)) {
            return $storedCredential->toArrayForBinding($binding);
        }

        try {
            if (
                \FChubRedsys\Subscription\RedsysStoredCredential::fromArray($existing)->toPlainArray()
                === $storedCredential->toPlainArray()
            ) {
                if (!(new \FChubRedsys\Subscription\RedsysStoredCredentialProtector())->looksProtected($existing)) {
                    return $storedCredential->toArrayForBinding($binding);
                }

                try {
                    \FChubRedsys\Subscription\RedsysStoredCredential::fromProtectedArrayForBinding($existing, $binding);

                    /** @var array<string, int|string> $existing */
                    return $existing;
                } catch (\Throwable) {
                    return $storedCredential->toArrayForBinding($binding);
                }
            }
        } catch (\Throwable) {
            // If the existing payload is malformed, replace it with a fresh protected value.
        }

        return $storedCredential->toArrayForBinding($binding);
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, string> $gatewayContext
     * @return array<string, string>
     */
    private function transactionCredentialBinding(object $transaction, array $meta, array $gatewayContext): array
    {
        return array_filter([
            'scope' => 'transaction',
            'transaction_id' => ObjectAccess::getString($transaction, 'id'),
            'transaction_uuid' => ObjectAccess::getString($transaction, 'uuid'),
            'order_reference' => (string) ($meta[Constants::META_ORDER_REFERENCE] ?? $gatewayContext['order_reference'] ?? ''),
            'mode' => (string) ($meta[Constants::META_PAYMENT_MODE] ?? $gatewayContext['payment_mode'] ?? ''),
            'merchant_code' => (string) ($meta[Constants::META_MERCHANT_CODE] ?? $gatewayContext['merchant_code'] ?? ''),
            'terminal' => (string) ($meta[Constants::META_TERMINAL] ?? $gatewayContext['terminal'] ?? ''),
            'signature_key_fingerprint' => (string) (
                $meta[Constants::META_SIGNATURE_KEY_FINGERPRINT]
                ?? $gatewayContext['signature_key_fingerprint']
                ?? ''
            ),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @param array<string, string> $incoming
     * @return array<string, string>
     */
    private function mergeStringMap(mixed $existing, array $incoming): array
    {
        if (!is_array($existing)) {
            return $incoming;
        }

        $merged = [];
        foreach ($existing as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            $stringValue = trim((string) $value);
            if ($stringValue !== '') {
                $merged[$key] = $stringValue;
            }
        }

        return array_merge($merged, $incoming);
    }
}
