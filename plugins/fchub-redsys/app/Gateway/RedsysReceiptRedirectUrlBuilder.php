<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysReceiptRedirectUrlBuilder
{
    public function __construct(
        private readonly RedsysReceiptRequestClassifier $requestClassifier = new RedsysReceiptRequestClassifier()
    ) {
    }

    /**
     * @param array<string, mixed> $query
     */
    public function build(array $query, string $requestUri, string $transactionHash): string
    {
        $redirectQuery = [];

        foreach ($query as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $queryKey = (string) $key;
            if ($this->requestClassifier->isTransientReturnQueryKey($queryKey)) {
                continue;
            }

            $redirectQuery[$queryKey] = (string) $value;
        }

        $redirectQuery['trx_hash'] = $transactionHash;

        return $this->buildCurrentUrl($requestUri, $redirectQuery);
    }

    /**
     * @param array<string, string> $query
     */
    private function buildCurrentUrl(string $requestUri, array $query): string
    {
        $path = $this->parseUrl($requestUri, PHP_URL_PATH);
        $relativePath = is_string($path) ? ltrim($path, '/') : '';
        $homeRoot = function_exists('home_url') ? home_url('/') : site_url('/');
        $sitePath = $this->parseUrl($homeRoot, PHP_URL_PATH);
        $sitePrefix = is_string($sitePath) ? trim($sitePath, '/') : '';

        if ($sitePrefix !== '' && ($relativePath === $sitePrefix || str_starts_with($relativePath, $sitePrefix . '/'))) {
            $relativePath = ltrim(substr($relativePath, strlen($sitePrefix)), '/');
        }

        $baseUrl = $relativePath !== ''
            ? (function_exists('home_url') ? home_url($relativePath) : site_url($relativePath))
            : $homeRoot;

        $queryString = http_build_query($query);

        return $queryString === '' ? $baseUrl : $baseUrl . '?' . $queryString;
    }

    /**
     * @return array<string, mixed>|string|int|null|false
     */
    private function parseUrl(string $url, ?int $component = null)
    {
        if (function_exists('wp_parse_url')) {
            return $component === null ? wp_parse_url($url) : wp_parse_url($url, $component);
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHPUnit bootstrap uses minimal WP stubs without wp_parse_url().
        return $component === null ? parse_url($url) : parse_url($url, $component);
    }
}
