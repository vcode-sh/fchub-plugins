<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Tests\Unit\Storage;

use FChubMultiCurrency\Storage\Queries\RateHistoryQuery;
use FChubMultiCurrency\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class RateHistoryQueryTest extends TestCase
{
    #[Test]
    public function testHistoryLookupPreparesTheRateTableIdentifierAndValues(): void
    {
        (new RateHistoryQuery())->forPair('usd', 'eur', 12);

        $this->assertStringContainsString(
            "FROM `wp_fchub_mc_rate_history` WHERE base_currency = 'USD' AND quote_currency = 'EUR'",
            implode(' ', $GLOBALS['wpdb']->queries),
        );
    }

    #[Test]
    public function testPruningPreparesTheRateTableIdentifier(): void
    {
        (new RateHistoryQuery())->pruneOlderThan(30);

        $queries = implode(' ', $GLOBALS['wpdb']->queries);
        $this->assertStringContainsString('DELETE rh FROM `wp_fchub_mc_rate_history` rh', $queries);
        $this->assertStringContainsString('WHERE rh.fetched_at <', $queries);
    }

    #[Test]
    public function testPruningPreservesLatestRowPerCurrencyPair(): void
    {
        (new RateHistoryQuery())->pruneOlderThan(90);

        $queries = implode(' ', $GLOBALS['wpdb']->queries);
        $this->assertStringContainsString('LEFT JOIN (', $queries);
        $this->assertStringContainsString('MAX(fetched_at) AS max_fetched_at', $queries);
        $this->assertStringContainsString('GROUP BY base_currency, quote_currency', $queries);
        $this->assertStringContainsString('AND keep_rows.id IS NULL', $queries);
    }
}
