<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysGatewayDiagnosticsPresenter
{
    /**
     * @param string|array<string, mixed> $listenerUrlOrDiagnostics
     * @param array<string, mixed> $diagnostics
     * @return array<string, string>
     */
    public static function describe(string|array $listenerUrlOrDiagnostics, array $diagnostics = []): array
    {
        $input = self::normalizeInput($listenerUrlOrDiagnostics, $diagnostics);
        $settings = new RedsysSettings();
        $mode = self::resolveMode($input, $settings);
        $callbackUrl = self::firstString($input, ['callback_url', 'listener_url']);

        return [
            'callback_url' => $callbackUrl !== '' ? $callbackUrl : 'Not available yet.',
            'store_mode' => $mode === 'live' ? 'Live' : 'Test',
            'redirect_endpoint' => self::firstString($input, ['redirect_endpoint'])
                ?: $settings->getRedirectEndpointForMode($mode),
            'rest_endpoint' => self::firstString($input, ['rest_endpoint'])
                ?: $settings->getRestEndpointForMode($mode),
            'callback_https' => self::describeCallbackHttps($callbackUrl),
            'latest_notification' => self::describeLatestNotification($input['latest_notification'] ?? $input['notification'] ?? null),
            'latest_error' => self::describeLatestError($input['latest_error'] ?? $input['error'] ?? null),
        ];
    }

    /**
     * @param string|array<string, mixed> $listenerUrlOrDiagnostics
     * @param array<string, mixed> $diagnostics
     * @return array<string, mixed>
     */
    private static function normalizeInput(string|array $listenerUrlOrDiagnostics, array $diagnostics): array
    {
        if (is_array($listenerUrlOrDiagnostics)) {
            return array_merge($listenerUrlOrDiagnostics, $diagnostics);
        }

        return array_merge([
            'callback_url' => $listenerUrlOrDiagnostics,
        ], $diagnostics);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function resolveMode(array $input, RedsysSettings $settings): string
    {
        $mode = self::firstString($input, ['mode', 'store_mode', 'environment']);

        return $mode !== '' ? $settings->normalizeMode($mode) : $settings->getMode();
    }

    private static function describeCallbackHttps(string $callbackUrl): string
    {
        if ($callbackUrl === '') {
            return 'Not available yet.';
        }

        $scheme = self::parseUrl($callbackUrl, PHP_URL_SCHEME);

        return is_string($scheme) && strtolower($scheme) === 'https' ? 'Yes' : 'No';
    }

    private static function describeLatestNotification(mixed $notification): string
    {
        if (is_string($notification)) {
            $notification = trim($notification);

            return $notification !== '' ? $notification : 'No callback notification recorded yet.';
        }

        if (!is_array($notification)) {
            return 'No callback notification recorded yet.';
        }

        $parts = array_filter([
            self::firstString($notification, ['timestamp', 'recorded_at', 'received_at', 'notification_received_at', 'at']),
            self::firstString($notification, ['status', 'result']),
            self::firstString($notification, ['summary', 'message', 'explanation']),
            self::firstString($notification, ['response_code', 'code']),
        ], static fn (string $value): bool => $value !== '');

        return $parts !== [] ? implode(' | ', $parts) : 'No callback notification recorded yet.';
    }

    private static function describeLatestError(mixed $error): string
    {
        if (is_string($error)) {
            $error = trim($error);

            return $error !== '' ? $error : 'No gateway error recorded yet.';
        }

        if (!is_array($error)) {
            return 'No gateway error recorded yet.';
        }

        $parts = array_filter([
            self::firstString($error, ['code', 'error_code', 'response_code']),
            self::firstString($error, ['explanation', 'message', 'summary']),
        ], static fn (string $value): bool => $value !== '');

        return $parts !== [] ? implode(' | ', $parts) : 'No gateway error recorded yet.';
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string> $keys
     */
    private static function firstString(array $values, array $keys): string
    {
        foreach ($keys as $key) {
            if (!array_key_exists($key, $values) || !is_scalar($values[$key])) {
                continue;
            }

            $value = trim((string) $values[$key]);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @return array<string, mixed>|string|int|null|false
     */
    private static function parseUrl(string $url, ?int $component = null)
    {
        if (function_exists('wp_parse_url')) {
            return $component === null ? wp_parse_url($url) : wp_parse_url($url, $component);
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHPUnit bootstrap uses minimal WP stubs without wp_parse_url().
        return $component === null ? parse_url($url) : parse_url($url, $component);
    }
}
