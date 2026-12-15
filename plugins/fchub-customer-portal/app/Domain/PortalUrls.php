<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Domain;

defined('ABSPATH') || exit;

/** Joins portal routes and recognises requests inside the configured portal path. */
final readonly class PortalUrls
{
    public function __construct(private string $baseUrl)
    {
    }

    /** @param array<string, scalar|null> $query */
    public function url(string $path = '', array $query = []): string
    {
        $url = rtrim($this->baseUrl, '/') . '/' . trim($path, '/');
        $encoded = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $url . ($encoded === '' ? '' : '?' . $encoded);
    }

    public function relativePath(string $requestUri): ?string
    {
        $base = wp_parse_url($this->baseUrl, PHP_URL_PATH);
        $request = wp_parse_url($requestUri, PHP_URL_PATH);
        if ($base === false || $request === false) {
            return null;
        }

        $root = trim($base ?? '', '/');
        $path = trim($request ?? '', '/');
        if ($path === $root) {
            return '';
        }
        if ($root === '') {
            return $path;
        }
        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : null;
    }
}
