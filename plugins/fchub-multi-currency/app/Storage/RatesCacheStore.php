<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Storage;

use FChubMultiCurrency\Domain\ValueObjects\ExchangeRate;

defined('ABSPATH') || exit;

final class RatesCacheStore
{
    private const CACHE_GROUP = 'fchub_mc_rates';
    private const TTL = 3600;
    private const MISSING_SENTINEL = '__MISSING__';

    /**
     * Single cache read distinguishing a rate hit, a cached miss, and an uncached miss.
     *
     * @return array{hit: bool, rate: ?ExchangeRate}
     */
    public function lookup(string $baseCurrency, string $quoteCurrency): array
    {
        $cached = wp_cache_get(self::cacheKey($baseCurrency, $quoteCurrency), self::CACHE_GROUP);

        if ($cached === self::MISSING_SENTINEL) {
            return ['hit' => true, 'rate' => null];
        }

        if (
            is_array($cached)
            && isset($cached['base_currency'], $cached['quote_currency'], $cached['rate'])
        ) {
            return ['hit' => true, 'rate' => ExchangeRate::from($cached)];
        }

        return ['hit' => false, 'rate' => null];
    }

    public function get(string $baseCurrency, string $quoteCurrency): ?ExchangeRate
    {
        return $this->lookup($baseCurrency, $quoteCurrency)['rate'];
    }

    public function isMissing(string $baseCurrency, string $quoteCurrency): bool
    {
        $key = self::cacheKey($baseCurrency, $quoteCurrency);

        return wp_cache_get($key, self::CACHE_GROUP) === self::MISSING_SENTINEL;
    }

    public function markMissing(string $baseCurrency, string $quoteCurrency): void
    {
        $key = self::cacheKey($baseCurrency, $quoteCurrency);

        wp_cache_set($key, self::MISSING_SENTINEL, self::CACHE_GROUP, self::TTL);
    }

    public function set(ExchangeRate $rate): void
    {
        $payload = self::serializeRate($rate);
        $key = self::cacheKey($rate->baseCurrency, $rate->quoteCurrency);

        wp_cache_set($key, $payload, self::CACHE_GROUP, self::TTL);

        $allKey = self::allCacheKey($rate->baseCurrency);
        $existingAll = wp_cache_get($allKey, self::CACHE_GROUP);
        if (is_array($existingAll)) {
            $existingAll[strtoupper($rate->quoteCurrency)] = $payload;
            wp_cache_set($allKey, $existingAll, self::CACHE_GROUP, self::TTL);
        }
    }

    /**
     * @return array<string, ExchangeRate>|null
     */
    public function getAllForBase(string $baseCurrency): ?array
    {
        $cached = wp_cache_get(self::allCacheKey($baseCurrency), self::CACHE_GROUP);

        if ($cached === false || !is_array($cached)) {
            return null;
        }

        $rates = [];
        foreach ($cached as $quote => $row) {
            if (is_array($row) && isset($row['base_currency'], $row['quote_currency'], $row['rate'])) {
                $rates[strtoupper((string) $quote)] = ExchangeRate::from($row);
            }
        }

        return $rates;
    }

    /**
     * @param array<ExchangeRate> $rates
     */
    public function setAllForBase(string $baseCurrency, array $rates): void
    {
        $map = [];
        foreach ($rates as $rate) {
            $quote = strtoupper($rate->quoteCurrency);
            $payload = self::serializeRate($rate);
            $map[$quote] = $payload;
            wp_cache_set(self::cacheKey($baseCurrency, $quote), $payload, self::CACHE_GROUP, self::TTL);
        }

        wp_cache_set(self::allCacheKey($baseCurrency), $map, self::CACHE_GROUP, self::TTL);
    }

    public function deleteAllForBase(string $baseCurrency): bool
    {
        return wp_cache_delete(self::allCacheKey($baseCurrency), self::CACHE_GROUP);
    }

    public function delete(string $baseCurrency, string $quoteCurrency): bool
    {
        $key = self::cacheKey($baseCurrency, $quoteCurrency);
        $allKey = self::allCacheKey($baseCurrency);
        $existingAll = wp_cache_get($allKey, self::CACHE_GROUP);
        if (is_array($existingAll)) {
            unset($existingAll[strtoupper($quoteCurrency)]);
            wp_cache_set($allKey, $existingAll, self::CACHE_GROUP, self::TTL);
        }

        return wp_cache_delete($key, self::CACHE_GROUP);
    }

    /**
     * @param array<string> $quoteCurrencies
     */
    public function deleteMany(string $baseCurrency, array $quoteCurrencies): void
    {
        foreach ($quoteCurrencies as $quote) {
            $this->delete($baseCurrency, $quote);
        }
    }

    public function flush(): void
    {
        if (function_exists('wp_cache_flush_group')) {
            wp_cache_flush_group(self::CACHE_GROUP);
        }
    }

    /**
     * @return array{base_currency: string, quote_currency: string, rate: string, provider: string, fetched_at: string}
     */
    private static function serializeRate(ExchangeRate $rate): array
    {
        return [
            'base_currency'  => $rate->baseCurrency,
            'quote_currency' => $rate->quoteCurrency,
            'rate'           => $rate->rate,
            'provider'       => $rate->provider->value,
            'fetched_at'     => $rate->fetchedAt,
        ];
    }

    private static function cacheKey(string $base, string $quote): string
    {
        return 'pair:' . strtoupper($base) . '_' . strtoupper($quote);
    }

    private static function allCacheKey(string $base): string
    {
        return 'all:' . strtoupper($base);
    }
}
