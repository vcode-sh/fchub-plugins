<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysNotificationDuplicateGuard
{
    private readonly RedsysNotificationStoredCredentialExtractor $storedCredentialExtractor;

    public function __construct(
        private readonly RedsysNotificationPayloadReader $payloadReader,
        ?RedsysNotificationStoredCredentialExtractor $storedCredentialExtractor = null
    ) {
        $this->storedCredentialExtractor = $storedCredentialExtractor
            ?? new RedsysNotificationStoredCredentialExtractor($this->payloadReader);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function isSafeAuthorisedDuplicate(object $transaction, array $payload): bool
    {
        $responseCode = $this->payloadReader->read($payload, ['Ds_Response', 'DS_RESPONSE']);
        if (!RedsysResponseCodes::isPaymentAuthorised($responseCode)) {
            return false;
        }

        $orderReference = strtoupper($this->payloadReader->read($payload, ['Ds_Order', 'DS_ORDER', 'DS_MERCHANT_ORDER']));
        if ($orderReference === '') {
            return false;
        }

        $vendorChargeId = strtoupper(trim(ObjectAccess::getString($transaction, 'vendor_charge_id')));
        if ($vendorChargeId !== '' && $vendorChargeId !== $orderReference) {
            return false;
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        $storedOrderReference = strtoupper(trim((string) ($meta[Constants::META_ORDER_REFERENCE] ?? '')));
        if ($storedOrderReference !== '' && $storedOrderReference !== $orderReference) {
            return false;
        }

        return $this->matchesOptionalMeta($meta, Constants::META_RESPONSE_CODE, $responseCode)
            && $this->matchesOptionalMeta(
                $meta,
                Constants::META_AUTH_CODE,
                $this->payloadReader->read($payload, ['Ds_AuthorisationCode', 'DS_AUTHORISATIONCODE'])
            )
            && $this->matchesOptionalMeta(
                $meta,
                Constants::META_PAY_METHOD,
                $this->payloadReader->read($payload, ['Ds_ProcessedPayMethod', 'DS_PROCESSEDPAYMETHOD'])
            )
            && $this->matchesStoredCredential(
                $meta,
                $this->storedCredentialExtractor->extract($payload)
            );
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function matchesOptionalMeta(array $meta, string $key, string $expected): bool
    {
        $stored = trim((string) ($meta[$key] ?? ''));

        if ($stored === '') {
            return true;
        }

        return $stored === $expected;
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function matchesStoredCredential(array $meta, ?RedsysStoredCredential $incoming): bool
    {
        $stored = $meta[Constants::META_STORED_CREDENTIAL] ?? null;
        if (!is_array($stored)) {
            return $incoming === null || ($meta['redsys_deferred_stored_credential'] ?? '') === 'yes';
        }

        if ($incoming === null) {
            return true;
        }

        try {
            return RedsysStoredCredential::fromArray($stored)->toPlainArray() === $incoming->toPlainArray();
        } catch (\Throwable) {
            return false;
        }
    }
}
