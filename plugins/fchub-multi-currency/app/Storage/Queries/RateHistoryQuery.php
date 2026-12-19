<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Storage\Queries;

use FChubMultiCurrency\Domain\ValueObjects\ExchangeRate;
use FChubMultiCurrency\Support\Constants;

defined('ABSPATH') || exit;

final class RateHistoryQuery
{
    /**
     * @return array<ExchangeRate>
     */
    public function forPair(string $baseCurrency, string $quoteCurrency, int $limit = 30): array
    {
        global $wpdb;
        $table = $wpdb->prefix . Constants::TABLE_RATE_HISTORY;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative history must display the current append-only rate records.
        $results = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE base_currency = %s AND quote_currency = %s ORDER BY fetched_at DESC LIMIT %d",
                $table,
                strtoupper($baseCurrency),
                strtoupper($quoteCurrency),
                $limit,
            ),
            ARRAY_A,
        );

        return array_map(
            fn(array $row) => ExchangeRate::from($row),
            $results,
        );
    }

    public function pruneOlderThan(int $days): int
    {
        global $wpdb;
        $table = $wpdb->prefix . Constants::TABLE_RATE_HISTORY;

        $cutoff = gmdate('Y-m-d H:i:s', time() - ($days * DAY_IN_SECONDS));

        // Preserve the latest row per (base_currency, quote_currency) so manual
        // and last-known fallback rates are never wiped out by retention.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This bounded custom-table retention write has no WordPress CRUD equivalent and no query cache.
        return (int) $wpdb->query(
            $wpdb->prepare(
                "DELETE rh FROM %i rh
                LEFT JOIN (
                    SELECT MAX(latest.id) AS id
                    FROM %i latest
                    INNER JOIN (
                        SELECT base_currency, quote_currency, MAX(fetched_at) AS max_fetched_at
                        FROM %i
                        GROUP BY base_currency, quote_currency
                    ) grouped
                        ON latest.base_currency = grouped.base_currency
                        AND latest.quote_currency = grouped.quote_currency
                        AND latest.fetched_at = grouped.max_fetched_at
                    GROUP BY latest.base_currency, latest.quote_currency
                ) keep_rows ON rh.id = keep_rows.id
                WHERE rh.fetched_at < %s
                  AND keep_rows.id IS NULL",
                $table,
                $table,
                $table,
                $cutoff,
            ),
        );
    }
}
