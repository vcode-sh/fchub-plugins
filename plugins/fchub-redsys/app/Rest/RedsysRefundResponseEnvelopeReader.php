<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysRefundResponseEnvelopeReader
{
    private const MAX_RESPONSE_BODY_LENGTH = 32768;
    private const MAX_SIGNATURE_VERSION_LENGTH = 64;
    private const MAX_MERCHANT_PARAMETERS_LENGTH = 8192;
    private const MAX_SIGNATURE_LENGTH = 2048;

    public function read(RedsysRestHttpResponse $response): RedsysRefundResponseEnvelope
    {
        $body = $response->body();
        if (strlen($body) > self::MAX_RESPONSE_BODY_LENGTH) {
            throw new RedsysRestResponseException('Redsys REST response body exceeds the allowed size limit.');
        }

        $envelope = $this->decodeJson($body);

        $errorCode = $this->readOptionalStringField($envelope, ['errorCode', 'ErrorCode']);
        if ($errorCode !== null) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
            throw new RedsysRestResponseException(
                sprintf(
                    'Redsys REST request was rejected with error code %1$s: %2$s',
                    $errorCode,
                    RedsysResponseCodes::describe($errorCode)
                ),
                0,
                null,
                $errorCode
            );
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return new RedsysRefundResponseEnvelope(
            $this->readStringField($envelope, ['Ds_SignatureVersion', 'DS_SIGNATUREVERSION'], self::MAX_SIGNATURE_VERSION_LENGTH),
            $this->readStringField($envelope, ['Ds_MerchantParameters', 'DS_MERCHANTPARAMETERS'], self::MAX_MERCHANT_PARAMETERS_LENGTH),
            $this->readStringField($envelope, ['Ds_Signature', 'DS_SIGNATURE', 'Ds_Merchant_Signature'], self::MAX_SIGNATURE_LENGTH)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $body): array
    {
        try {
            $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new RedsysRestResponseException('Redsys REST response body is not valid JSON.', 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new RedsysRestResponseException('Redsys REST response body must decode to an object.');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    private function readStringField(array $payload, array $keys, int $maxLength): string
    {
        $value = $this->readOptionalStringField($payload, $keys, $maxLength);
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
    private function readOptionalStringField(array $payload, array $keys, ?int $maxLength = null): ?string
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
            if ($maxLength !== null && strlen($value) > $maxLength) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
                throw new RedsysRestResponseException('Invalid Redsys response field: ' . $key . '.');
            }

            return $value === '' ? null : $value;
        }

        return null;
    }
}
