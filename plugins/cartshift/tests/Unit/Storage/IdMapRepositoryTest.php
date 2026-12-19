<?php

declare(strict_types=1);

namespace CartShift\Tests\Unit\Storage;

use CartShift\Storage\IdMapRepository;
use CartShift\Support\Constants;
use CartShift\Tests\Unit\PluginTestCase;

/**
 * BUG 2: the ID map used to issue one uncached SELECT per lookup, which on a
 * 50k-order store meant hundreds of thousands of single-row queries.
 */
final class IdMapRepositoryTest extends PluginTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['_cartshift_test_id_map_rows'] = [];

        // The fake honours the realm predicate AND the source namespace. Without
        // the first the tests below could not tell "excludes simulated rows"
        // from "there were none"; without the second they could not tell
        // "scoped to this source" from "there was only ever one source".
        $GLOBALS['_cartshift_test_get_var_callback'] = static function (string $query): string|null {
            if (!str_contains($query, 'cartshift_id_map')) {
                return null;
            }

            preg_match("/entity_type = '([^']*)' AND wc_id = '([^']*)'/", $query, $matches);
            $realOnly  = str_contains($query, 'is_simulated = 0');
            $sourceKey = self::sourceKeyIn($query);

            foreach ($GLOBALS['_cartshift_test_id_map_rows'] as $row) {
                if ($row['entity_type'] !== $matches[1] || $row['wc_id'] !== $matches[2]) {
                    continue;
                }

                if ($sourceKey !== null && $row['source_key'] !== $sourceKey) {
                    continue;
                }

                if ($realOnly && $row['is_simulated'] === 1) {
                    continue;
                }

                return (string) $row['fc_id'];
            }

            return null;
        };

        $GLOBALS['_cartshift_test_get_results_callback'] = static function (string $query): array {
            if (!str_contains($query, 'cartshift_id_map')) {
                return [];
            }

            preg_match("/entity_type = '([^']*)'/", $query, $matches);
            $realOnly  = str_contains($query, 'is_simulated = 0');
            $sourceKey = self::sourceKeyIn($query);

            $rows = [];
            foreach ($GLOBALS['_cartshift_test_id_map_rows'] as $row) {
                if ($row['entity_type'] !== $matches[1]) {
                    continue;
                }

                if ($sourceKey !== null && $row['source_key'] !== $sourceKey) {
                    continue;
                }

                if ($realOnly && $row['is_simulated'] === 1) {
                    continue;
                }

                $rows[] = (object) ['wc_id' => (string) $row['wc_id'], 'fc_id' => $row['fc_id']];
            }

            return $rows;
        };
    }

    private static function sourceKeyIn(string $query): string|null
    {
        return preg_match("/source_key = '([^']*)'/", $query, $matches) === 1 ? $matches[1] : null;
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['_cartshift_test_get_var_callback'],
            $GLOBALS['_cartshift_test_get_results_callback'],
            $GLOBALS['_cartshift_test_id_map_rows'],
        );

        parent::tearDown();
    }

    public function testRepeatedHitLookupsQueryOnlyOnce(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '10', 555);

        $repo = new IdMapRepository();

        $this->assertSame(555, $repo->getFcId(Constants::ENTITY_PRODUCT, '10'));
        $this->assertSame(555, $repo->getFcId(Constants::ENTITY_PRODUCT, '10'));
        $this->assertSame(555, $repo->getFcId(Constants::ENTITY_PRODUCT, '10'));

        $this->assertSame(1, $this->countQueries('get_var'), 'A repeated hit must not re-query');
    }

    public function testRepeatedMissLookupsQueryOnlyOnce(): void
    {
        $repo = new IdMapRepository();

        $this->assertNull($repo->getFcId(Constants::ENTITY_ORDER, '404'));
        $this->assertNull($repo->getFcId(Constants::ENTITY_ORDER, '404'));

        $this->assertSame(1, $this->countQueries('get_var'), 'A repeated miss must not re-query');
    }

    public function testDistinctKeysAreCachedIndependently(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '1', 11);
        $this->seedRow(Constants::ENTITY_VARIATION, '1', 22);

        $repo = new IdMapRepository();

        $this->assertSame(11, $repo->getFcId(Constants::ENTITY_PRODUCT, '1'));
        $this->assertSame(22, $repo->getFcId(Constants::ENTITY_VARIATION, '1'));
        $this->assertSame(11, $repo->getFcId(Constants::ENTITY_PRODUCT, '1'));

        $this->assertSame(2, $this->countQueries('get_var'));
    }

    public function testStorePopulatesTheMemo(): void
    {
        $repo = new IdMapRepository();

        $repo->store(Constants::ENTITY_VARIATION, '77', 888, 'mig-1');

        $this->assertSame(888, $repo->getFcId(Constants::ENTITY_VARIATION, '77'));
        $this->assertSame(0, $this->countQueries('get_var'), 'A stored mapping must be readable without a query');
    }

    public function testStoreOverwritesAMemoisedMiss(): void
    {
        $repo = new IdMapRepository();

        $this->assertNull($repo->getFcId(Constants::ENTITY_VARIATION, '77'));

        $repo->store(Constants::ENTITY_VARIATION, '77', 888, 'mig-1');

        $this->assertSame(888, $repo->getFcId(Constants::ENTITY_VARIATION, '77'));
    }

    public function testGetMapForEntityTypeLoadsWholeTypeInOneQuery(): void
    {
        $this->seedRow(Constants::ENTITY_CATEGORY, '10', 100);
        $this->seedRow(Constants::ENTITY_CATEGORY, '11', 101);
        $this->seedRow(Constants::ENTITY_BRAND, '12', 102);

        $repo = new IdMapRepository();

        $this->assertSame(['10' => 100, '11' => 101], $repo->getMapForEntityType(Constants::ENTITY_CATEGORY));
        $this->assertSame(1, $this->countQueries('get_results'));
    }

    public function testGetMapForEntityTypeFeedsTheMemo(): void
    {
        $this->seedRow(Constants::ENTITY_CATEGORY, '10', 100);

        $repo = new IdMapRepository();
        $repo->getMapForEntityType(Constants::ENTITY_CATEGORY);

        $this->assertSame(100, $repo->getFcId(Constants::ENTITY_CATEGORY, '10'));
        $this->assertSame(0, $this->countQueries('get_var'));
    }

    public function testGetMapForEntityTypeKeepsTheFirstRowOnDuplicates(): void
    {
        $this->seedRow(Constants::ENTITY_CATEGORY, '10', 100);
        $this->seedRow(Constants::ENTITY_CATEGORY, '10', 999);

        $repo = new IdMapRepository();

        $this->assertSame(['10' => 100], $repo->getMapForEntityType(Constants::ENTITY_CATEGORY));
    }

    public function testTruncateFlushesTheMemo(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '10', 555);

        $repo = new IdMapRepository();
        $repo->getFcId(Constants::ENTITY_PRODUCT, '10');

        $GLOBALS['_cartshift_test_id_map_rows'] = [];
        $repo->truncate();

        $this->assertNull($repo->getFcId(Constants::ENTITY_PRODUCT, '10'));
    }

    public function testDeleteByMigrationFlushesTheMemo(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '10', 555);

        $repo = new IdMapRepository();
        $repo->getFcId(Constants::ENTITY_PRODUCT, '10');

        $GLOBALS['_cartshift_test_id_map_rows'] = [];
        $repo->deleteByMigration('mig-1');

        $this->assertNull($repo->getFcId(Constants::ENTITY_PRODUCT, '10'));
    }

    public function testDeleteCreatedByMigrationFlushesTheMemo(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '10', 555);

        $repo = new IdMapRepository();
        $repo->getFcId(Constants::ENTITY_PRODUCT, '10');

        $GLOBALS['_cartshift_test_id_map_rows'] = [];
        $repo->deleteCreatedByMigration('mig-1');

        $this->assertNull($repo->getFcId(Constants::ENTITY_PRODUCT, '10'));
    }

    /**
     * A dry run's mappings have to survive the request that made them, so they go
     * to the database — flagged, and never anywhere else.
     */
    public function testSimulationWritesFlaggedRowsRatherThanNothing(): void
    {
        $repo = new IdMapRepository();
        $repo->setSimulating(true);

        $repo->store(Constants::ENTITY_PRODUCT, '101', 5001, 'mig-1', true);

        $inserts = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'insert',
        ));

        $this->assertCount(1, $inserts, 'A dry run must persist its mapping, or it dies with the request.');
        $this->assertSame('wp_cartshift_id_map', $inserts[0][1], 'And nowhere but CartShift\'s own table.');
        $this->assertSame(1, $inserts[0][2]['is_simulated']);
    }

    public function testARealRunWritesUnflaggedRows(): void
    {
        $repo = new IdMapRepository();

        $repo->store(Constants::ENTITY_PRODUCT, '101', 5001, 'mig-1', true);

        $inserts = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'insert',
        ));

        $this->assertCount(1, $inserts);
        $this->assertSame(0, $inserts[0][2]['is_simulated']);
    }

    /**
     * The safety-critical invariant of the whole simulated-persistence design.
     *
     * A simulated row points at an ID no FluentCart record has. If a real
     * migration could resolve one, it would write a reference to nothing — a
     * corruption that no error surfaces and no log records.
     */
    public function testARealRunNeverResolvesASimulatedRow(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '101', 900000042, simulated: true);

        $repo = new IdMapRepository();

        $this->assertNull(
            $repo->getFcId(Constants::ENTITY_PRODUCT, '101'),
            'A real migration must not see a dry run\'s leftovers.',
        );
        $this->assertSame(
            [],
            $repo->getMapForEntityType(Constants::ENTITY_PRODUCT),
            'Bulk rehydration must exclude the simulated realm too.',
        );
    }

    public function testADryRunResolvesBothRealmsAndPrefersTheRealRow(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '101', 77);
        $this->seedRow(Constants::ENTITY_PRODUCT, '202', 900000042, simulated: true);

        $repo = new IdMapRepository();
        $repo->setSimulating(true);

        $this->assertSame(77, $repo->getFcId(Constants::ENTITY_PRODUCT, '101'), 'Real rows still resolve.');
        $this->assertSame(900000042, $repo->getFcId(Constants::ENTITY_PRODUCT, '202'), 'So do this run\'s own.');
    }

    /**
     * The memo cannot outlive a realm switch: a miss recorded while simulated rows
     * were invisible is not a miss once they are.
     */
    public function testSwitchingRealmFlushesTheMemo(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '101', 900000042, simulated: true);

        $repo = new IdMapRepository();
        $this->assertNull($repo->getFcId(Constants::ENTITY_PRODUCT, '101'));

        $repo->setSimulating(true);

        $this->assertSame(900000042, $repo->getFcId(Constants::ENTITY_PRODUCT, '101'));
    }

    /**
     * The where clause gained `source_key` when v7 landed: a purge must clear
     * this source's rehearsal without touching another source's. The realm
     * assertion is unchanged — that is still the point of the method.
     */
    public function testPurgeSimulatedDeletesOnlyTheSimulatedRealm(): void
    {
        $repo = new IdMapRepository();
        $repo->purgeSimulated();

        $deletes = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'delete',
        ));

        $this->assertCount(1, $deletes);
        $this->assertSame(['is_simulated' => 1, 'source_key' => 'local'], $deletes[0][2]);
    }

    // ──────────────────────────────────────────────
    // Source namespace (schema v7)
    // ──────────────────────────────────────────────

    /**
     * Same-site migration is the overwhelming majority of runs and must not
     * have to say anything about source keys at all.
     */
    public function testTheDefaultSourceKeyIsLocal(): void
    {
        $repo = new IdMapRepository();

        $repo->store(Constants::ENTITY_PRODUCT, '101', 5001, 'mig-1');

        $inserts = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'insert',
        ));

        $this->assertSame('local', $inserts[0][2]['source_key']);
    }

    public function testAnExplicitSourceKeyIsWritten(): void
    {
        $repo = new IdMapRepository('lapka-klub');

        $repo->store(Constants::ENTITY_PRODUCT, '101', 5001, 'mig-1');

        $inserts = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'insert',
        ));

        $this->assertSame('lapka-klub', $inserts[0][2]['source_key']);
    }

    /**
     * The reason the column exists. Two WooCommerce installs hand out the same
     * small integers, and product 101 from the club site is not product 101
     * from the shop site — however much the ID map used to think otherwise.
     */
    public function testTheSameNumericIdInTwoSourcesResolvesSeparately(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '101', 11);
        $this->seedRow(Constants::ENTITY_PRODUCT, '101', 22, sourceKey: 'lapka-klub');

        $this->assertSame(11, (new IdMapRepository())->getFcId(Constants::ENTITY_PRODUCT, '101'));
        $this->assertSame(22, (new IdMapRepository('lapka-klub'))->getFcId(Constants::ENTITY_PRODUCT, '101'));
    }

    public function testAReadNeverCrossesIntoAnotherSource(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '101', 22, sourceKey: 'lapka-klub');

        $this->assertNull(
            (new IdMapRepository())->getFcId(Constants::ENTITY_PRODUCT, '101'),
            'A local run must not resolve another source\'s mapping.',
        );
    }

    public function testBulkRehydrationIsScopedToTheSourceToo(): void
    {
        $this->seedRow(Constants::ENTITY_CATEGORY, '10', 100);
        $this->seedRow(Constants::ENTITY_CATEGORY, '11', 202, sourceKey: 'lapka-klub');

        $this->assertSame(['10' => 100], (new IdMapRepository())->getMapForEntityType(Constants::ENTITY_CATEGORY));
        $this->assertSame(
            ['11' => 202],
            (new IdMapRepository('lapka-klub'))->getMapForEntityType(Constants::ENTITY_CATEGORY),
        );
    }

    public function testDeletesAreScopedToTheSource(): void
    {
        $repo = new IdMapRepository('lapka-klub');

        $repo->deleteByMigration('mig-1');

        $deletes = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'delete',
        ));

        $this->assertSame(
            ['migration_id' => 'mig-1', 'source_key' => 'lapka-klub'],
            $deletes[0][2],
        );
    }

    public function testRollbackAndFinalisationReadsAreScopedToTheSource(): void
    {
        (new IdMapRepository('lapka-klub'))->getAllByEntityType(Constants::ENTITY_PRODUCT, 'mig-1');
        (new IdMapRepository('lapka-klub'))->getCreatedByMigration(Constants::ENTITY_PRODUCT, 'mig-1');

        $queries = array_values(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $q): bool => $q[0] === 'get_results' && str_contains((string) $q[1], 'cartshift_id_map'),
        ));

        $this->assertCount(2, $queries);

        foreach ($queries as $query) {
            $this->assertStringContainsString("source_key = 'lapka-klub'", (string) $query[1]);
        }
    }

    public function testStoreRevertsMemoEntryWhenTransactionRollsBack(): void
    {
        $repo = new IdMapRepository();

        \CartShift\Support\DatabaseTransaction::begin();
        $repo->store(Constants::ENTITY_ORDER, '901', 7001, 'mig-tx');
        $this->assertSame(7001, $repo->getFcId(Constants::ENTITY_ORDER, '901'));

        \CartShift\Support\DatabaseTransaction::rollback();

        $this->assertNull(
            $repo->getFcId(Constants::ENTITY_ORDER, '901'),
            'A rolled-back store() must not poison the in-request memo with a phantom FC ID.',
        );
    }

    public function testStoreRestoresPreviouslyMemoisedMissWhenTransactionRollsBack(): void
    {
        $repo = new IdMapRepository();

        $this->assertNull($repo->getFcId(Constants::ENTITY_ORDER, '902'));

        \CartShift\Support\DatabaseTransaction::begin();
        $repo->store(Constants::ENTITY_ORDER, '902', 7002, 'mig-tx');
        $this->assertSame(7002, $repo->getFcId(Constants::ENTITY_ORDER, '902'));

        \CartShift\Support\DatabaseTransaction::rollback();

        $this->assertNull($repo->getFcId(Constants::ENTITY_ORDER, '902'));
    }

    public function testFlushRuntimeCacheFlushesIdMapMemo(): void
    {
        $this->seedRow(Constants::ENTITY_PRODUCT, '55', 550);
        $repo = new IdMapRepository();
        $this->assertSame(550, $repo->getFcId(Constants::ENTITY_PRODUCT, '55'));

        $GLOBALS['_cartshift_test_id_map_rows'] = [];
        \CartShift\Domain\Migration\MigrationOrchestrator::flushRuntimeCache($repo);

        $this->assertNull($repo->getFcId(Constants::ENTITY_PRODUCT, '55'));
    }

    private function seedRow(
        string $entityType,
        string $wcId,
        int $fcId,
        bool $simulated = false,
        string $sourceKey = 'local',
    ): void {
        $GLOBALS['_cartshift_test_id_map_rows'][] = [
            'entity_type'  => $entityType,
            'wc_id'        => $wcId,
            'fc_id'        => $fcId,
            'is_simulated' => $simulated ? 1 : 0,
            'source_key'   => $sourceKey,
        ];
    }

    private function countQueries(string $kind): int
    {
        return count(array_filter(
            $GLOBALS['_cartshift_test_queries'] ?? [],
            static fn (array $query): bool => $query[0] === $kind
                && str_contains((string) $query[1], 'cartshift_id_map'),
        ));
    }
}
