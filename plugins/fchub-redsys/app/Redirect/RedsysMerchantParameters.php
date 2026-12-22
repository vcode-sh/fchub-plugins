<?php

declare(strict_types=1);

namespace FChubRedsys\Redirect;

final class RedsysMerchantParameters
{
    private const MAX_JSON_DEPTH = 8;

    private const MAX_ENCODED_BYTES = 65536;

    /**
     * @param array<string, mixed> $parameters
     */
    public static function encode(array $parameters): string
    {
        $payload = $parameters === [] ? new \stdClass() : $parameters;
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return self::base64UrlEncodeSafe($json);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decode(string $encodedParameters): array
    {
        if (strlen($encodedParameters) > self::MAX_ENCODED_BYTES) {
            throw new \InvalidArgumentException('Redsys merchant parameters payload exceeds maximum allowed size.');
        }

        $json = self::base64UrlDecodeSafe($encodedParameters);
        $trimmedJson = ltrim($json);

        if ($trimmedJson === '' || !str_starts_with($trimmedJson, '{')) {
            throw new \InvalidArgumentException('Invalid Redsys merchant parameters payload.');
        }

        try {
            $decoded = json_decode($json, true, self::MAX_JSON_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception chaining only; not direct HTML output.
            throw new \InvalidArgumentException('Invalid Redsys merchant parameters payload.', 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new \InvalidArgumentException('Invalid Redsys merchant parameters payload.');
        }

        foreach ($decoded as $key => $value) {
            unset($value);

            if (!is_string($key)) {
                throw new \InvalidArgumentException('Invalid Redsys merchant parameters payload.');
            }
        }

        return $decoded;
    }

    public static function base64UrlEncodeSafe(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    public static function base64UrlDecodeSafe(string $value): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Invalid Redsys base64-url payload.');
        }

        $normalized = strtr($trimmed, '-_ ', '+/+');
        $normalized = str_pad($normalized, strlen($normalized) + ((4 - strlen($normalized) % 4) % 4), '=', STR_PAD_RIGHT);
        $decoded = base64_decode($normalized, true);

        if ($decoded === false) {
            throw new \InvalidArgumentException('Invalid Redsys base64-url payload.');
        }

        return $decoded;
    }
}
