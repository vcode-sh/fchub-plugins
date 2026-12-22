<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysNotificationPayloadReader
{
    private const MAX_SIGNATURE_VERSION_LENGTH = 64;
    private const MAX_MERCHANT_PARAMETERS_LENGTH = 8192;
    private const MAX_SIGNATURE_LENGTH = 2048;

    /**
     * @param array<string, mixed> $request
     */
    public function assertRequiredEnvelopeFields(array $request): void
    {
        foreach (
            [
                'Ds_SignatureVersion' => self::MAX_SIGNATURE_VERSION_LENGTH,
                'Ds_MerchantParameters' => self::MAX_MERCHANT_PARAMETERS_LENGTH,
                'Ds_Signature' => self::MAX_SIGNATURE_LENGTH,
            ] as $field => $maxLength
        ) {
            if (!isset($request[$field]) || $request[$field] === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
                throw new RedsysNotificationException('Missing field: ' . $field, 400);
            }

            if (!is_scalar($request[$field])) {
                throw new RedsysNotificationException('Invalid signed response', 400);
            }

            if (strlen((string) $request[$field]) > $maxLength) {
                throw new RedsysNotificationException('Invalid signed response', 400);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function assertScalarPayloadFields(array $payload): void
    {
        foreach ($payload as $key => $value) {
            if (!is_string($key) || (!is_scalar($value) && $value !== null)) {
                throw new RedsysNotificationException('Invalid signed response', 400);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     */
    public function read(array $payload, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $payload)) {
                continue;
            }

            if (!is_scalar($payload[$key]) && $payload[$key] !== null) {
                throw new RedsysNotificationException('Invalid signed response', 400);
            }

            $stringValue = (string) ($payload[$key] ?? '');
            if (in_array(strtoupper($key), ['DS_MERCHANTDATA', 'DS_MERCHANT_MERCHANTDATA', 'DS_DATE', 'DS_HOUR'], true)) {
                $stringValue = rawurldecode($stringValue);
            }

            return sanitize_text_field($stringValue);
        }

        return '';
    }
}
