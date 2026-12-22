<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Redirect\RedsysOrderReference;

final class RedsysRefundResponsePayloadReader
{
    public function read(string $merchantParameters): RedsysRefundResponsePayload
    {
        try {
            $payload = RedsysMerchantParameters::decode($merchantParameters);
        } catch (\InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new RedsysRestResponseException('Invalid Redsys REST merchant parameters.', 0, $exception);
        }

        $orderReference = $this->readStringField($payload, ['Ds_Order', 'DS_ORDER']);
        try {
            RedsysOrderReference::assertValid($orderReference);
        } catch (\InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new RedsysRestResponseException('Invalid Redsys response order reference.', 0, $exception);
        }

        $amount = $this->readAmount($payload);
        $currency = $this->readStringField($payload, ['Ds_Currency', 'DS_CURRENCY']);
        $responseCode = $this->readStringField($payload, ['Ds_Response', 'DS_RESPONSE']);
        $merchantCode = $this->readStringField($payload, ['Ds_MerchantCode', 'DS_MERCHANTCODE']);
        $terminal = $this->readStringField($payload, ['Ds_Terminal', 'DS_TERMINAL']);
        $authorisationCode = $this->readAuthorisationCode($payload);

        if (preg_match('/^\d{3,4}$/', $responseCode) !== 1) {
            throw new RedsysRestResponseException('Redsys response code must be a 3 or 4 digit number.');
        }

        return new RedsysRefundResponsePayload(
            $orderReference,
            $amount,
            $currency,
            $responseCode,
            $merchantCode,
            $terminal,
            $authorisationCode,
            $payload
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readStringField(array $payload, array $keys): string
    {
        $value = $this->readOptionalStringField($payload, $keys);
        if ($value === null) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
            throw new RedsysRestResponseException('Missing Redsys response field: ' . $keys[0] . '.');
        }

        return $value;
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

    /**
     * @param array<string, mixed> $payload
     */
    private function readAmount(array $payload): int
    {
        $amount = $this->readStringField($payload, ['Ds_Amount', 'DS_AMOUNT']);
        if (preg_match('/^\d{1,12}$/', $amount) !== 1) {
            throw new RedsysRestResponseException('Redsys response amount must be a numeric value up to 12 digits.');
        }

        return (int) $amount;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function readAuthorisationCode(array $payload): ?string
    {
        try {
            return RedsysRefundAuthorisationCode::normalizeResponseOptional(
                $this->readOptionalStringField($payload, ['Ds_AuthorisationCode', 'DS_AUTHORISATIONCODE'])
            );
        } catch (\InvalidArgumentException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message and chaining only; not direct HTML output.
            throw new RedsysRestResponseException($exception->getMessage(), 0, $exception);
        }
    }
}
