<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

final class Assets
{
    public static function url(string $relativePath): string
    {
        $url = FCHUB_REDSYS_URL . ltrim($relativePath, '/');
        $siteUrl = function_exists('home_url')
            ? home_url('/')
            : (function_exists('site_url') ? site_url('/') : '');
        $siteScheme = $siteUrl !== '' ? self::parseUrl($siteUrl, PHP_URL_SCHEME) : null;

        if (!is_string($siteScheme) || $siteScheme === '') {
            return $url;
        }

        $parts = self::parseUrl($url);
        if (!is_array($parts) || !isset($parts['scheme'])) {
            return $url;
        }

        return preg_replace('/^' . preg_quote((string) $parts['scheme'], '/') . ':/i', $siteScheme . ':', $url, 1)
            ?? $url;
    }

    public static function path(string $relativePath): string
    {
        return FCHUB_REDSYS_PATH . ltrim($relativePath, '/');
    }

    public static function version(string $relativePath): string
    {
        $path = self::path($relativePath);

        if (!is_file($path)) {
            return FCHUB_REDSYS_VERSION;
        }

        $mtime = filemtime($path);

        return $mtime === false
            ? FCHUB_REDSYS_VERSION
            : FCHUB_REDSYS_VERSION . '.' . (string) $mtime;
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
