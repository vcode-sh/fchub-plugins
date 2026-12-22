<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class Json
{
    /**
     * @param array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    public static function decodeArray(mixed $value, array $fallback = []): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return $fallback;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : $fallback;
    }

    /**
     * @param array<string, mixed> $value
     */
    public static function encodeArray(array $value): string
    {
        $encoded = wp_json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (! is_string($encoded)) {
            throw new \RuntimeException('Could not encode JSON payload.');
        }

        return $encoded;
    }
}
