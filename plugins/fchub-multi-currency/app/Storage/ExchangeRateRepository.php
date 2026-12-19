<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Storage;

use FChubMultiCurrency\Domain\ValueObjects\ExchangeRate;
use FChubMultiCurrency\Support\Constants;
use FChubMultiCurrency\Support\Logger;

defined('ABSPATH') || exit;

final class ExchangeRateRepository
{
    public function findLatest(string $baseCurrency, string $quoteCurrency): ?ExchangeRate
    {
        global $wpdb;
        $table = $wpdb->prefix . Constants::TABLE_RATE_HISTORY;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This authoritative fallback must see the latest persisted rate; service-level projection caching occurs above the repository.
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE base_currency = %s AND quote_currency = %s ORDER BY fetched_at DESC, id DESC LIMIT 1",
                $table,
                strtoupper($baseCurrency),
                strtoupper($quoteCurrency),
            ),
            ARRAY_A,
        );

        if ($row === null) {
            return null;
        }

        return ExchangeRate::from($row);
    }

    /**
     * @return array<ExchangeRate>
     */
    public function findAllLatest(string $baseCurrency): array
    {
        global $wpdb;
        $table = $wpdb->prefix . Constants::TABLE_RATE_HISTORY;
        $base = strtoupper($baseCurrency);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Refresh, diagnostics, and public-rate consumers require the current persisted rate set.
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT rh.*
                FROM %i rh
                INNER JOIN (
                    SELECT MAX(latest.id) AS id
                    FROM %i latest
                    INNER JOIN (
                        SELECT quote_currency, MAX(fetched_at) AS max_fetched_at
                        FROM %i
                        WHERE base_currency = %s
                        GROUP BY quote_currency
                    ) grouped
                        ON latest.base_currency = %s
                        AND latest.quote_currency = grouped.quote_currency
                        AND latest.fetched_at = grouped.max_fetched_at
                    GROUP BY latest.quote_currency
                ) current_rates ON rh.id = current_rates.id",
                $table,
                $table,
                $table,
                $base,
                $base,
            ),
            ARRAY_A,
        );

        return array_map(
            fn(array $row) => ExchangeRate::from($row),
            $results,
        );
    }

    public function insert(ExchangeRate $rate): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . Constants::TABLE_RATE_HISTORY;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- $wpdb->insert is the WordPress CRUD API for the plugin-owned rate history.
        $result = $wpdb->insert($table, [
            'base_currency'  => $rate->baseCurrency,
            'quote_currency' => $rate->quoteCurrency,
            'rate'           => $rate->rate,
            'provider'       => $rate->provider->value,
            'fetched_at'     => $rate->fetchedAt,
        ]);

        if ($result === false) {
            Logger::error('Failed to insert exchange rate', [
                'currency'  => $rate->quoteCurrency,
                'db_error'  => $wpdb->last_error,
            ]);
            return false;
        }

        return true;
    }

    /**
     * @param array<ExchangeRate> $rates
     */
    public function insertMany(array $rates): bool
    {
        if ($rates === []) {
            return true;
        }

        global $wpdb;
        $table = $wpdb->prefix . Constants::TABLE_RATE_HISTORY;
        $rows = array_fill(0, count($rates), '(%s, %s, %s, %s, %s)');
        $values = [$table];

        foreach ($rates as $rate) {
            array_push(
                $values,
                $rate->baseCurrency,
                $rate->quoteCurrency,
                $rate->rate,
                $rate->provider->value,
                $rate->fetchedAt,
            );
        }

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The row placeholders are generated here; every value still passes through wpdb::prepare().
        $query = $wpdb->prepare(
            'INSERT INTO %i (base_currency, quote_currency, rate, provider, fetched_at) VALUES '
                . implode(', ', $rows),
            ...$values,
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared -- A single already-prepared multi-row INSERT keeps one exchange-rate snapshot atomic.
        $result = $wpdb->query($query);
        if ($result === false) {
            Logger::error('Failed to insert exchange-rate snapshot', [
                'db_error' => $wpdb->last_error ?? '',
                'count' => count($rates),
            ]);
            return false;
        }

        return true;
    }
}
