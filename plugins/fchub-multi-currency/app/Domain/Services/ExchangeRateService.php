<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Domain\Services;

use FChubMultiCurrency\Domain\Enums\StaleRateFallback;
use FChubMultiCurrency\Domain\ValueObjects\ExchangeRate;
use FChubMultiCurrency\Storage\ExchangeRateRepository;
use FChubMultiCurrency\Storage\RatesCacheStore;

defined('ABSPATH') || exit;

final class ExchangeRateService
{
    public function __construct(
        private ExchangeRateRepository $repository,
        private RatesCacheStore $cache,
    ) {
    }

    /**
     * Loads every latest rate for a base currency, using the base-level cache map.
     *
     * @return array<ExchangeRate>
     */
    public function getAllLatest(string $baseCurrency): array
    {
        $cached = $this->cache->getAllForBase($baseCurrency);
        if ($cached !== null) {
            return array_values($cached);
        }

        $rates = $this->repository->findAllLatest($baseCurrency);
        $this->cache->setAllForBase($baseCurrency, $rates);

        return $rates;
    }

    /**
     * Loads every rate for a base currency in one read and caches the complete map.
     *
     * Persistent object caches then serve subsequent page renders with zero DB
     * queries, and missing quote currencies resolve from the cached map without
     * triggering per-currency fallback lookups.
     */
    public function primeCache(string $baseCurrency): void
    {
        $this->getAllLatest($baseCurrency);
    }

    public function getRate(string $baseCurrency, string $quoteCurrency): ?ExchangeRate
    {
        if ($baseCurrency === $quoteCurrency) {
            return new ExchangeRate(
                baseCurrency: $baseCurrency,
                quoteCurrency: $quoteCurrency,
                rate: '1.00000000',
                provider: \FChubMultiCurrency\Domain\Enums\RateProvider::Manual,
                fetchedAt: gmdate('Y-m-d H:i:s'),
            );
        }

        $cached = $this->cache->lookup($baseCurrency, $quoteCurrency);

        if ($cached['hit']) {
            return $cached['rate'];
        }

        $allForBase = $this->cache->getAllForBase($baseCurrency);
        if ($allForBase !== null) {
            return $allForBase[strtoupper($quoteCurrency)] ?? null;
        }

        $rate = $this->repository->findLatest($baseCurrency, $quoteCurrency);

        if ($rate !== null) {
            $this->cache->set($rate);
        } else {
            $this->cache->markMissing($baseCurrency, $quoteCurrency);
        }

        return $rate;
    }

    public function getUsableRate(
        string $baseCurrency,
        string $quoteCurrency,
        int $maxAgeSeconds,
        StaleRateFallback $fallback,
    ): ?ExchangeRate {
        $rate = $this->getRate($baseCurrency, $quoteCurrency);

        if ($rate === null || !$rate->isStale($maxAgeSeconds)) {
            return $rate;
        }

        return $fallback === StaleRateFallback::LastKnown ? $rate : null;
    }
}
