<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Storage;

use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Bootstrap\Services;
use FChubPaymentPlans\Storage\AttemptRepository;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\Migrations;
use FChubPaymentPlans\Storage\ProductCatalogReader;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleReportingQuery;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class StorageRepositoriesTest extends PluginTestCase
{
    public function testMigrationsCreateAllThreeTablesOnceAndPersistDbVersion(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $container = new ServiceContainer();
        Services::register($container);
        $migrations = $container->get(Migrations::class);

        self::assertTrue($migrations->needsMigration());

        $migrations->migrate();
        self::assertFalse($migrations->needsMigration());

        // Second run is a no-op once DB version matches.
        $migrations->migrate();

        self::assertSame(Constants::DB_VERSION, get_option(Constants::OPTION_DB_VERSION));
        self::assertTrue($GLOBALS['_fchub_payment_plans_test_option_autoload'][Constants::OPTION_DB_VERSION] ?? null);
        $deltaSql = $GLOBALS['_fchub_payment_plans_test_dbdelta'] ?? [];
        self::assertCount(3, $deltaSql);
        self::assertStringContainsString('CREATE TABLE wp_fchub_payment_plan_schedules', $deltaSql[0]);
        self::assertStringContainsString('UNIQUE KEY deposit_order_id (deposit_order_id)', $deltaSql[0]);
        self::assertStringContainsString('KEY user_due (user_id, due_at_gmt)', $deltaSql[0]);
        self::assertStringContainsString('CREATE TABLE wp_fchub_payment_plan_attempts', $deltaSql[1]);
        self::assertStringContainsString('UNIQUE KEY schedule_attempt (schedule_id, attempt_no)', $deltaSql[1]);
        self::assertStringContainsString('CREATE TABLE wp_fchub_payment_plan_events', $deltaSql[2]);
    }

    public function testScheduleRepositoryEnforcesIdempotencyPreparedSqlCorruptJsonToleranceAndLookups(): void
    {
        $wpdb = new FakeWpdb();
        $repo = new ScheduleRepository($wpdb);
        $malicious = "uuid'); DROP TABLE wp_users; --";

        $id = $repo->insert($this->schedulePayload([
            'uuid' => $malicious,
            'customer_id' => 301,
            'user_id' => null,
            'deposit_order_id' => 901,
            'balance_order_id' => 902,
            'native_renewal_order_id' => 903,
            'config' => ['buyer_note' => $malicious],
        ]));
        $duplicateId = $repo->insert($this->schedulePayload([
            'uuid' => 'different-uuid',
            'deposit_order_id' => 901,
        ]));

        self::assertSame($id, $duplicateId);
        $row = $repo->findByDepositOrderId(901);
        self::assertSame($malicious, $row['uuid']);
        self::assertSame($malicious, $row['config']['buyer_note']);
        $this->assertPreparedTemplatesDoNotContain($wpdb, $malicious);

        // Corrupt JSON in DB degrades to empty config array instead of throwing.
        $wpdb->tables[$repo->table()][] = $this->scheduleRow(['id' => 99, 'config' => '{corrupt']);
        self::assertSame([], $repo->find(99)['config']);

        // Lookup by any order ID and combined customer/user query in 1 SQL round-trip.
        $id2 = $repo->insert($this->schedulePayload([
            'customer_id' => 999,
            'user_id' => 401,
            'deposit_order_id' => 904,
        ]));

        self::assertSame($id, $repo->findByBalanceOrderId(902)['id'] ?? null);
        self::assertSame($id, $repo->findByAnyOrderId(901)['id'] ?? null);
        self::assertSame($id, $repo->findByAnyOrderId(902)['id'] ?? null);
        self::assertSame($id, $repo->findByAnyOrderId(903)['id'] ?? null);
        self::assertNull($repo->findByAnyOrderId(9999));

        $customerOnly = $repo->findForCustomer(301);
        self::assertSame([$id], array_column($customerOnly, 'id'));

        $queriesBefore = count($wpdb->preparedQueries);
        $combined = $repo->findForCustomerOrUser(301, 401);
        self::assertSame($queriesBefore + 1, count($wpdb->preparedQueries));
        self::assertSame([$id, $id2], array_column($combined, 'id'));
    }

    public function testScheduleAcquireLockIsAtomicAndRespectsStaleWindow(): void
    {
        $wpdb = new FakeWpdb();
        $repo = new ScheduleRepository($wpdb);
        $id = $repo->insert($this->schedulePayload(['deposit_order_id' => 995]));

        $queriesBefore = count($wpdb->preparedQueries);
        self::assertTrue($repo->acquireLock($id, 'token-a', '2026-09-15 10:00:00', '2026-09-15 09:45:00'));
        self::assertSame($queriesBefore + 1, count($wpdb->preparedQueries));

        // Competing worker before stale threshold is rejected atomically.
        self::assertFalse($repo->acquireLock($id, 'token-b', '2026-09-15 10:05:00', '2026-09-15 09:50:00'));

        // Same worker can refresh its own lock.
        self::assertTrue($repo->acquireLock($id, 'token-a', '2026-09-15 10:05:00', '2026-09-15 09:50:00'));

        // Competing worker takes over once locked_at_gmt <= staleBefore.
        self::assertTrue($repo->acquireLock($id, 'token-b', '2026-09-15 10:25:00', '2026-09-15 10:10:00'));
        self::assertSame('token-b', $repo->find($id)['lock_token'] ?? null);

        // releaseLock is a single atomic UPDATE: wrong token fails in 1 query without clearing lock.
        $queriesBeforeWrongRelease = count($wpdb->preparedQueries);
        self::assertFalse($repo->releaseLock($id, 'token-a'));
        self::assertSame($queriesBeforeWrongRelease + 1, count($wpdb->preparedQueries));
        self::assertSame('token-b', $repo->find($id)['lock_token'] ?? null);

        // Matching token releases atomically in 1 query.
        $queriesBeforeRelease = count($wpdb->preparedQueries);
        self::assertTrue($repo->releaseLock($id, 'token-b'));
        self::assertSame($queriesBeforeRelease + 1, count($wpdb->preparedQueries));
        self::assertNull($repo->find($id)['lock_token']);
        self::assertNull($repo->find($id)['locked_at_gmt']);
    }

    public function testScheduleReportingQueryHandlesStatusGroupsSearchPaginationCountsAndCurrencySummary(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $reporting = new ScheduleReportingQuery($wpdb);

        $wpdb->tables['wp_posts'] = [
            ['ID' => 10, 'post_title' => 'Alpine Retreat'],
            ['ID' => 20, 'post_title' => 'Berlin Workshop'],
        ];
        $wpdb->tables['wp_fct_customers'] = [
            ['id' => 101, 'email' => 'alice@example.test', 'first_name' => 'Alice', 'last_name' => 'Kowalski'],
            ['id' => 102, 'email' => 'bob@example.test', 'first_name' => 'Bob', 'last_name' => 'Nowak'],
        ];

        $s1 = $schedules->insert($this->schedulePayload([
            'uuid' => 'sched-overdue-1',
            'status' => 'overdue',
            'customer_id' => 101,
            'deposit_order_id' => 1001,
            'product_id' => 10,
            'currency' => 'EUR',
            'balance_amount' => 30000,
            'due_at_gmt' => '2026-09-01 08:00:00',
        ]));
        $s2 = $schedules->insert($this->schedulePayload([
            'uuid' => 'sched-pending-2',
            'status' => 'pending',
            'customer_id' => 102,
            'deposit_order_id' => 1002,
            'balance_order_id' => 2002,
            'product_id' => 20,
            'currency' => 'USD',
            'balance_amount' => 15000,
            'due_at_gmt' => '2026-09-20 08:00:00',
        ]));
        $schedules->insert($this->schedulePayload([
            'uuid' => 'sched-paid-3',
            'status' => 'paid',
            'customer_id' => 101,
            'deposit_order_id' => 1003,
            'product_id' => 10,
            'currency' => 'EUR',
            'balance_amount' => 50000,
            'due_at_gmt' => '2026-08-01 08:00:00',
        ]));
        $schedules->insert($this->schedulePayload([
            'uuid' => 'sched-canceled-4',
            'status' => 'canceled',
            'customer_id' => 102,
            'deposit_order_id' => 1004,
            'product_id' => 20,
            'currency' => 'USD',
            'balance_amount' => 99900,
            'due_at_gmt' => '2026-08-05 08:00:00',
        ]));

        // Its payment link has ended, but the customer still owes the money.
        $s5 = $schedules->insert($this->schedulePayload([
            'uuid' => 'sched-expired-5',
            'status' => 'expired',
            'customer_id' => 103,
            'deposit_order_id' => 1005,
            'product_id' => 30,
            'currency' => 'GBP',
            'balance_amount' => 7000,
            'due_at_gmt' => '2026-09-05 08:00:00',
        ]));

        // Status counts group accurately.
        self::assertSame([
            'all' => 5,
            'attention' => 2,
            'active' => 3,
            'paid' => 1,
            'closed' => 1,
        ], $reporting->statusCounts());

        // Outstanding excludes paid and canceled; sorted alphabetically by currency.
        self::assertSame(['EUR' => 30000, 'GBP' => 7000, 'USD' => 15000], $reporting->outstandingByCurrency());

        // Attention filter returns earliest-due first.
        $attention = $reporting->queryPaginated(['status' => 'attention']);
        self::assertSame(2, $attention['total']);
        self::assertSame([$s1, $s5], array_column($attention['items'], 'id'));

        // Active filter orders by due_at_gmt ASC.
        $active = $reporting->queryPaginated(['status' => 'active']);
        self::assertSame([$s1, $s5, $s2], array_column($active['items'], 'id'));

        // Text search matches product title and customer email; numeric search matches balance_order_id.
        $byProduct = $reporting->queryPaginated(['search' => 'Berlin']);
        self::assertSame(2, $byProduct['total']);
        $byEmail = $reporting->queryPaginated(['search' => 'alice@example.test']);
        self::assertSame(2, $byEmail['total']);
        $byBalanceOrder = $reporting->queryPaginated(['search' => '2002']);
        self::assertSame([$s2], array_column($byBalanceOrder['items'], 'id'));

        // Pagination bounds.
        $page2 = $reporting->queryPaginated(['per_page' => 2, 'page' => 2]);
        self::assertSame(5, $page2['total']);
        self::assertSame(3, $page2['total_pages']);
        self::assertCount(2, $page2['items']);

        // Batch customer lookup skips invalid IDs and formats full name.
        self::assertSame([], $reporting->customersByIds([0, -5]));
        $customers = $reporting->customersByIds([101, 102, 101]);
        self::assertSame([
            101 => ['email' => 'alice@example.test', 'name' => 'Alice Kowalski'],
            102 => ['email' => 'bob@example.test', 'name' => 'Bob Nowak'],
        ], $customers);
    }

    public function testAttemptAndEventRepositoriesEncodeJsonSafelyAndTolerateCorruptRows(): void
    {
        $wpdb = new FakeWpdb();
        $attempts = new AttemptRepository($wpdb);
        $events = new EventRepository($wpdb);
        $malicious = "ref'); DROP TABLE wp_fchub_payment_plan_attempts; --";

        $attemptId = $attempts->insert([
            'schedule_id' => 77,
            'attempt_no' => 1,
            'mode' => 'manual',
            'amount' => 25000,
            'currency' => 'EUR',
            'raw_ref' => ['gateway_ref' => $malicious],
        ]);
        $eventId = $events->record(77, 'balance_link_created', 'Balance link created.', ['gateway_ref' => $malicious]);

        self::assertSame($malicious, $attempts->find($attemptId)['raw_ref']['gateway_ref']);
        self::assertSame($malicious, $events->find($eventId)['context']['gateway_ref']);
        $this->assertPreparedTemplatesDoNotContain($wpdb, $malicious);

        $wpdb->tables[$attempts->table()][] = [
            'id' => 99,
            'schedule_id' => 77,
            'attempt_no' => 2,
            'raw_ref' => '{broken',
        ];
        $wpdb->tables[$events->table()][] = [
            'id' => 100,
            'schedule_id' => 77,
            'context' => '{broken',
        ];

        self::assertSame([], $attempts->find(99)['raw_ref']);
        self::assertSame([], $events->find(100)['context']);
    }

    public function testProductPlanConfigRepositoryAndCatalogReaderMemoizeValidateAndExcludeSubscriptions(): void
    {
        $wpdb = new FakeWpdb();
        $repo = new ProductPlanConfigRepository($wpdb);
        $catalog = new ProductCatalogReader($wpdb);
        $malicious = "Deposit'); DROP TABLE wp_fct_product_meta; --";

        $wpdb->tables['wp_fct_product_details'] = [
            [
                'post_id' => 596,
                'min_price' => 180000,
                'max_price' => 180000,
                'variation_type' => 'simple',
                'default_variation_id' => 433,
            ],
            [
                'post_id' => 600,
                'min_price' => 5000,
                'max_price' => 90000,
                'variation_type' => 'simple_variations',
            ],
        ];
        $wpdb->tables['wp_fct_product_variations'] = [
            [
                'id' => 433,
                'post_id' => 596,
                'item_price' => 180000,
                'payment_type' => 'onetime',
                'item_status' => 'active',
                'variation_title' => 'Standard',
            ],
            [
                'id' => 1,
                'post_id' => 600,
                'item_price' => 5000,
                'payment_type' => 'subscription',
                'item_status' => 'active',
                'variation_title' => 'Monthly Subscription',
            ],
            [
                'id' => 2,
                'post_id' => 600,
                'item_price' => 15000,
                'payment_type' => 'onetime',
                'item_status' => 'active',
                'variation_title' => 'Standard',
            ],
            [
                'id' => 3,
                'post_id' => 600,
                'item_price' => 50000,
                'payment_type' => 'onetime',
                'item_status' => 'active',
                'variation_title' => 'VIP',
            ],
        ];

        self::assertTrue($repo->save(596, [
            'enabled' => true,
            'label' => $malicious,
            'variation_overrides' => ['433' => ['deposit_amount' => 20000]],
        ]));

        self::assertSame($malicious, $repo->load(596)['label']);
        self::assertSame(20000, $repo->loadVariationOverride(596, 433)['deposit_amount']);
        $this->assertPreparedTemplatesDoNotContain($wpdb, $malicious);

        // Warm caches, then verify second reads execute 0 additional SQL queries.
        $repo->productSummary(596);
        $repo->defaultVariationId(596);
        $repo->variationMeta(433);
        $repo->activeVariationsForProduct(596);
        $repo->enabledProductIds();
        $queriesAfterWarm = count($wpdb->preparedQueries);

        self::assertSame(180000, $repo->productPriceMinor(596));
        self::assertSame('1,800.00 EUR', $repo->productSummary(596)['price_label']);
        self::assertSame(433, $repo->defaultVariationId(596));
        self::assertSame(180000, $repo->variationMeta(433)['item_price'] ?? null);
        self::assertCount(1, $repo->activeVariationsForProduct(596));
        self::assertSame([596], $repo->enabledProductIds());
        self::assertSame($queriesAfterWarm, count($wpdb->preparedQueries));

        // Variable product summary computes min/max exclusively from active non-subscription variations.
        $variableSummary = $catalog->productSummary(600);
        self::assertSame(15000, $variableSummary['min_price']);
        self::assertSame(50000, $variableSummary['max_price']);
        self::assertSame('simple_variations', $variableSummary['variation_type']);

        // Batch shopCardCandidates includes simple products (596) and skips variable products (600)
        // without poisoning $summaryCache with raw fct_product_details min_price (which includes subscriptions).
        $freshCatalog = new ProductCatalogReader($wpdb);
        $candidates = $freshCatalog->shopCardCandidates([596, 600]);
        self::assertCount(1, $candidates);
        self::assertSame(596, $candidates[0]['product_id']);
        self::assertSame(433, $candidates[0]['variation_id']);
        self::assertSame(180000, $candidates[0]['item_price']);
        self::assertSame(15000, $freshCatalog->productSummary(600)['min_price']);
        self::assertSame(50000, $freshCatalog->productSummary(600)['max_price']);

        // Corrupt meta degrades to [] after cache flush.
        $wpdb->tables[$wpdb->prefix . 'fct_product_meta'][0]['meta_value'] = '{broken';
        $repo->flushCache(596);
        self::assertSame([], $repo->load(596));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function schedulePayload(array $overrides = []): array
    {
        return array_replace([
            'uuid' => 'schedule-uuid',
            'customer_id' => 45,
            'deposit_order_id' => 900,
            'product_id' => 12,
            'variation_id' => 34,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:00:00',
            'due_at_local' => '2026-09-15 09:00',
            'due_timezone' => 'Europe/Warsaw',
        ], $overrides);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function scheduleRow(array $overrides = []): array
    {
        return array_replace($this->schedulePayload(), [
            'id' => 1,
            'status' => 'pending',
            'config' => null,
        ], $overrides);
    }

    private function assertPreparedTemplatesDoNotContain(FakeWpdb $wpdb, string $needle): void
    {
        $argumentContainedNeedle = false;

        foreach ($wpdb->preparedQueries as $prepared) {
            self::assertStringNotContainsString($needle, $prepared['query']);

            foreach ($prepared['args'] as $argument) {
                $argumentContainedNeedle = $argumentContainedNeedle || (is_string($argument) && str_contains($argument, $needle));
            }
        }

        self::assertTrue($argumentContainedNeedle, 'Hostile values must travel as prepared parameters, never interpolated SQL.');
    }
}
