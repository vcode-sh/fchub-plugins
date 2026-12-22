<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysMitRenewalResult;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysMitRenewalResponseVerifier
{
    public function __construct(
        private readonly RedsysRestConfiguration $configuration,
        private readonly ?RedsysRestSigner $signer = null,
        private readonly ?RedsysRefundResponseEnvelopeReader $envelopeReader = null,
        private readonly ?RedsysRefundResponsePayloadReader $payloadReader = null
    ) {
    }

    public function verify(
        RedsysMitRenewalContext $context,
        RedsysStoredCredential $credential,
        RedsysRestHttpResponse $response
    ): RedsysMitRenewalResult {
        $signer = $this->signer ?? new RedsysRestSigner();
        $envelope = ($this->envelopeReader ?? new RedsysRefundResponseEnvelopeReader())->read($response);

        if ($envelope->signatureVersion !== $this->configuration->signatureVersion()) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
            throw new RedsysRestResponseException(
                sprintf('Unexpected Redsys REST signature version: %s.', $envelope->signatureVersion)
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        try {
            $signatureIsValid = $signer->verify(
                $this->configuration->signatureKey(),
                $envelope->merchantParameters,
                $envelope->signature
            );
        } catch (\InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new RedsysRestResponseException('Invalid Redsys REST merchant parameters.', 0, $exception);
        }

        if (!$signatureIsValid) {
            throw new RedsysRestResponseException('Redsys REST response signature validation failed.');
        }

        $payload = ($this->payloadReader ?? new RedsysRefundResponsePayloadReader())->read($envelope->merchantParameters);
        $expectedCurrency = RedsysCurrencyMap::toNumericIso($context->currency);

        $this->assertHttpStatusSuccessful($response);

        if ($payload->orderReference !== $context->orderReference) {
            throw new RedsysRestResponseException('Redsys MIT renewal response order reference does not match the request.');
        }

        $expectedWireAmount = RedsysCurrencyMap::toWireAmount($context->amount, $context->currency);
        if ($payload->amount !== $expectedWireAmount) {
            throw new RedsysRestResponseException('Redsys MIT renewal response amount does not match the request.');
        }

        if (!$this->sameNumericIdentifier($payload->currency, $expectedCurrency)) {
            throw new RedsysRestResponseException('Redsys MIT renewal response currency does not match the request.');
        }

        if (!$this->sameNumericIdentifier($payload->merchantCode, $this->configuration->merchantCode())) {
            throw new RedsysRestResponseException('Redsys MIT renewal response merchant code does not match the request.');
        }

        if (!$this->sameNumericIdentifier($payload->terminal, $this->configuration->terminal())) {
            throw new RedsysRestResponseException('Redsys MIT renewal response terminal does not match the request.');
        }

        $storedCredential = $this->refreshStoredCredential($payload->payload, $credential);
        $this->assertTransactionTypeIfPresent($payload);

        if (RedsysResponseCodes::isPaymentAuthorised($payload->responseCode) && $payload->authorisationCode === null) {
            throw new RedsysRestResponseException('Redsys MIT renewal success response is missing an authorisation code.');
        }

        return new RedsysMitRenewalResult(
            $response->statusCode(),
            $payload->orderReference,
            $payload->amount,
            $payload->currency,
            $payload->responseCode,
            $payload->merchantCode,
            $payload->terminal,
            $payload->authorisationCode,
            $credential,
            $storedCredential,
            $payload->payload
        );
    }

    private function assertHttpStatusSuccessful(RedsysRestHttpResponse $response): void
    {
        if ($response->statusCode() >= 200 && $response->statusCode() < 300) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
        throw new RedsysRestResponseException(
            sprintf('Redsys REST response returned HTTP status %d.', $response->statusCode())
        );
        // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
    }

    /**
     * Refresh rotated card token/expiry from an MIT response while preserving the
     * original CIT COF transaction ID required by Redsys and card-scheme PSD2 rules.
     *
     * @param array<string, mixed> $payload
     */
    private function refreshStoredCredential(array $payload, RedsysStoredCredential $credential): RedsysStoredCredential
    {
        return new RedsysStoredCredential(
            $this->readOptionalStringField($payload, ['Ds_Merchant_Identifier', 'DS_MERCHANT_IDENTIFIER'])
                ?? $credential->merchantIdentifier(),
            $credential->cofTransactionId()
                ?? $this->readOptionalStringField($payload, ['Ds_Merchant_Cof_Txnid', 'DS_MERCHANT_COF_TXNID']),
            $this->readOptionalStringField($payload, ['Ds_ExpiryDate', 'DS_EXPIRYDATE', 'DS_EXPIRY_DATE'])
                ?? $credential->expiryDate()
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readOptionalStringField(array $payload, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            $value = $payload[$key];
            if ($value === null) {
                continue;
            }

            if (!is_scalar($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
                throw new RedsysRestResponseException('Invalid Redsys response field: ' . $key . '.');
            }

            $value = trim((string) $value);

            return $value === '' ? null : $value;
        }

        return null;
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

    private function assertTransactionTypeIfPresent(RedsysRefundResponsePayload $payload): void
    {
        foreach (['Ds_TransactionType', 'DS_TRANSACTIONTYPE'] as $key) {
            if (!array_key_exists($key, $payload->payload)) {
                continue;
            }

            $value = $payload->payload[$key];
            if ($value === null) {
                continue;
            }

            if (!is_scalar($value)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
                throw new RedsysRestResponseException('Invalid Redsys response field: ' . $key . '.');
            }

            if (trim((string) $value) !== '0') {
                throw new RedsysRestResponseException('Redsys MIT renewal response transaction type does not match the request.');
            }

            return;
        }
    }

    private function normalizeNumericIdentifier(string $value): string
    {
        $normalized = ltrim(trim($value), '0');

        return $normalized === '' ? '0' : $normalized;
    }
}
