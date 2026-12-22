<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\FluentCart;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Bootstrap\Modules\CheckoutModule;
use FChubPaymentPlans\Bootstrap\Modules\FluentCartIntegrationModule;
use FChubPaymentPlans\Bootstrap\Modules\FrontendProductModule;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Bootstrap\Services;
use FChubPaymentPlans\Domain\AutomaticCollection\NativeRenewalTracker;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\FluentCart\CustomerDashboardHooks;
use FChubPaymentPlans\FluentCart\CustomerMergeHooks;
use FChubPaymentPlans\FluentCart\DashboardStatsHooks;
use FChubPaymentPlans\FluentCart\DepositScheduleHooks;
use FChubPaymentPlans\FluentCart\OrderActivityLogger;
use FChubPaymentPlans\FluentCart\OrderEmailEntitlementsHooks;
use FChubPaymentPlans\FluentCart\ShopCardBadgeHooks;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;

final class PackageAIntegrationTest extends PluginTestCase
{
    public function testOrderActivityLoggerLogsSafelyAndSwallowsErrorsOrMissingTargets(): void
    {
        $logger = new OrderActivityLogger();
        $recorded = [];

        $order = new class ($recorded) {
            /** @param list<array{title: string, description: string, type: string, by: string}> $recorded */
            public function __construct(public array &$recorded)
            {
            }

            public function addLog(string $title, string $description = '', string $type = 'info', string $by = ''): void
            {
                $this->recorded[] = compact('title', 'description', 'type', 'by');
            }
        };

        self::assertTrue($logger->logOrder($order, 'Schedule created', 'Deposit confirmed.', 'info'));
        self::assertCount(1, $recorded);
        self::assertSame('Schedule created', $recorded[0]['title']);
        self::assertSame('Deposit confirmed.', $recorded[0]['description']);

        $throwingTarget = new class {
            public function addLog(string $title, string $description = '', string $type = 'info', string $by = ''): void
            {
                throw new \RuntimeException('DB unavailable');
            }
        };

        self::assertFalse($logger->logOrder($throwingTarget, 'Will fail safely'));
        self::assertFalse($logger->logOrder(new \stdClass(), 'No addLog method'));
        self::assertFalse($logger->logOrder(999999, 'Unknown order ID'));
        self::assertFalse($logger->logSubscription(999999, 'Unknown subscription ID'));
    }

    public function testDepositPaidAndAutomaticRenewalWriteNativeActivityLogs(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $events = new EventRepository($wpdb);
        $logger = new OrderActivityLogger();

        $orderLogs = [];
        $depositOrder = new class ($orderLogs) {
            public int $id = 1200;
            public int $customer_id = 42;
            public string $currency = 'EUR';
            public string $payment_method = 'stripe';
            /** @var array<string, mixed> */
            public array $meta = [];

            /** @param list<string> $logs */
            public function __construct(public array &$logs)
            {
                $this->meta = [
                    Constants::ORDER_META_SNAPSHOT => [
                        'version' => 1,
                        'product_id' => 10,
                        'variation_id' => 11,
                        'currency' => 'EUR',
                        'product_total' => 50000,
                        'deposit_amount' => 20000,
                        'balance_amount' => 30000,
                        'due_at_gmt' => '2026-10-01 10:00:00',
                        'due_at_local' => '2026-10-01 12:00:00',
                        'due_timezone' => 'Europe/Warsaw',
                        'collection_mode' => 'prefer_auto',
                        'projection_mode' => 'native_subscription',
                    ],
                ];
            }

            public function getMeta(string $key, mixed $default = null): mixed
            {
                return $this->meta[$key] ?? $default;
            }

            public function updateMeta(string $key, mixed $value): void
            {
                $this->meta[$key] = $value;
            }

            public function addLog(string $title, string $description = '', string $type = 'info', string $by = ''): void
            {
                $this->logs[] = $title . '|' . $type;
            }
        };

        $depositHooks = new DepositScheduleHooks(
            $schedules,
            new Clock(new DateTimeImmutable('2026-09-01 10:00:00', new DateTimeZone('UTC'))),
            $events,
            activityLogger: $logger,
        );
        $depositHooks->handlePaidDeposit([
            'order' => $depositOrder,
            'subscription' => (object) ['id' => 700, 'uuid' => 'sub-700', 'status' => 'active'],
        ]);

        self::assertContains('Payment plan schedule created|info', $orderLogs);

        $subLogs = [];
        $subscription = new class ($subLogs) {
            public int $id = 700;
            public string $status = 'completed';

            /** @param list<string> $logs */
            public function __construct(public array &$logs)
            {
            }

            public function addLog(string $title, string $description = '', string $type = 'info', string $by = ''): void
            {
                $this->logs[] = $title . '|' . $type;
            }
        };

        $renewalOrder = new class ($orderLogs) {
            public int $id = 1201;
            public string $payment_status = 'paid';
            public int $total_paid = 30000;
            /** @var array<string, mixed> */
            public array $meta = [];

            /** @param list<string> $logs */
            public function __construct(public array &$logs)
            {
            }

            public function updateMeta(string $key, mixed $value): void
            {
                $this->meta[$key] = $value;
            }

            public function addLog(string $title, string $description = '', string $type = 'info', string $by = ''): void
            {
                $this->logs[] = $title . '|' . $type;
            }
        };

        $tracker = new NativeRenewalTracker($schedules, $events, new RetryPlanner(), activityLogger: $logger);
        self::assertTrue($tracker->renewed([
            'subscription' => $subscription,
            'order' => $renewalOrder,
            'transaction' => (object) ['id' => 880],
        ], new DateTimeImmutable('2026-10-01 10:00:00', new DateTimeZone('UTC'))));

        self::assertContains('Automatic payment plan balance collected|info', $orderLogs);
        self::assertContains('Automatic payment plan balance collected|info', $subLogs);
    }

    public function testOrderEmailEntitlementsRendersForDepositOrderAndSkipsBalanceOrFullPaymentOrders(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $links = new BalanceOrderLinkService($schedules);

        $balanceOrder = new Order([
            'id' => 2002,
            'uuid' => 'bal-uuid-2002',
            'payment_status' => 'pending',
            'meta' => [Constants::ORDER_META_ROLE => 'balance'],
        ]);
        $schedules->insert([
            'uuid' => 'email-sched-1',
            'status' => 'manual_required',
            'customer_id' => 45,
            'user_id' => 9,
            'deposit_order_id' => 2001,
            'balance_order_id' => 2002,
            'product_id' => 12,
            'variation_id' => 13,
            'currency' => 'EUR',
            'product_total' => 50000,
            'deposit_amount' => 20000,
            'balance_amount' => 30000,
            'due_at_gmt' => '2026-09-20 10:00:00',
            'due_at_local' => '2026-09-20 12:00:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'balance_order' => ['payable_from_gmt' => '2026-09-10 10:00:00'],
            ],
        ]);

        $depositOrder = new Order([
            'id' => 2001,
            'currency' => 'EUR',
            'meta' => [Constants::ORDER_META_ROLE => 'deposit'],
        ]);

        $hooks = new OrderEmailEntitlementsHooks(
            $schedules,
            links: $links,
            clock: new Clock(new DateTimeImmutable('2026-09-15 10:00:00', new DateTimeZone('UTC'))),
        );

        $html = $hooks->renderHtml($depositOrder);
        self::assertStringContainsString('Payment Plan Schedule', $html);
        self::assertStringContainsString('200.00 EUR', $html);
        self::assertStringContainsString('300.00 EUR', $html);
        self::assertStringContainsString('Sep 20, 2026', $html);
        self::assertStringContainsString('Pay remaining balance', $html);
        self::assertStringContainsString('bal-uuid-2002', $html);

        self::assertSame('', $hooks->renderHtml($balanceOrder));

        $fullOrder = new Order([
            'id' => 2005,
            'currency' => 'EUR',
            'meta' => [
                Constants::ORDER_META_SNAPSHOT => [
                    'projection_mode' => 'full_payment',
                    'deposit_amount' => 50000,
                    'balance_amount' => 0,
                    'currency' => 'EUR',
                ],
            ],
        ]);
        self::assertSame('', $hooks->renderHtml($fullOrder));
    }

    public function testCustomerDashboardHooksShowOnlyOpenSchedulesAndLinkedSubscriptionNotes(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);

        new Order([
            'id' => 3001,
            'order_items' => [(object) ['post_title' => 'Retreat Seat', 'payment_type' => 'onetime']],
        ]);
        new Order([
            'id' => 3002,
            'uuid' => 'pay-now-3002',
            'payment_status' => 'pending',
        ]);

        $schedules->insert([
            'uuid' => 'dash-open-1',
            'status' => 'overdue',
            'customer_id' => 88,
            'user_id' => 88,
            'deposit_order_id' => 3001,
            'balance_order_id' => 3002,
            'fluentcart_subscription_id' => 880,
            'product_id' => 33,
            'variation_id' => 34,
            'currency' => 'EUR',
            'product_total' => 50000,
            'deposit_amount' => 20000,
            'balance_amount' => 30000,
            'due_at_gmt' => '2026-09-10 10:00:00',
            'due_at_local' => '2026-09-10 12:00:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => ['balance_order' => ['payable_from_gmt' => '2026-09-01 00:00:00']],
        ]);
        $schedules->insert([
            'uuid' => 'dash-paid-2',
            'status' => 'paid',
            'customer_id' => 88,
            'user_id' => 88,
            'deposit_order_id' => 3003,
            'product_id' => 35,
            'variation_id' => 36,
            'currency' => 'EUR',
            'product_total' => 40000,
            'deposit_amount' => 15000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-08-01 10:00:00',
            'due_at_local' => '2026-08-01 12:00:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);

        $hooks = new CustomerDashboardHooks(
            $schedules,
            clock: new Clock(new DateTimeImmutable('2026-09-15 10:00:00', new DateTimeZone('UTC'))),
        );

        $filtered = $hooks->appendDashboardCallout([
            'sections_parts' => [
                'before_orders_table' => '',
                'after_orders_table' => '',
            ],
        ], [
            'customer' => (object) ['id' => 88],
        ]);

        self::assertSame('', $filtered['sections_parts']['before_orders_table']);
        $afterHtml = (string) $filtered['sections_parts']['after_orders_table'];
        self::assertStringContainsString('Retreat Seat', $afterHtml);
        self::assertStringContainsString('300.00 EUR', $afterHtml);
        self::assertStringContainsString('Overdue', $afterHtml);
        self::assertStringContainsString('pay-now-3002', $afterHtml);
        self::assertStringNotContainsString('250.00 EUR', $afterHtml);

        $subParts = $hooks->appendSubscriptionNote(
            ['end_of_subscription' => ''],
            ['subscription' => (object) ['id' => 880]],
        );
        self::assertStringContainsString('300.00 EUR', (string) $subParts['end_of_subscription']);
        self::assertStringContainsString('Sep 10, 2026', (string) $subParts['end_of_subscription']);

        $unrelatedSubParts = $hooks->appendSubscriptionNote(
            ['end_of_subscription' => ''],
            ['subscription' => (object) ['id' => 999]],
        );
        self::assertSame('', $unrelatedSubParts['end_of_subscription']);
    }

    public function testDashboardStatsHooksComputePendingBalancesAndAttentionNotice(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $hooks = new DashboardStatsHooks($schedules);

        self::assertSame([], $hooks->appendPendingBalancesStat([]));
        self::assertSame([], $hooks->appendAttentionNotice([]));

        $schedules->insert([
            'uuid' => 'kpi-1',
            'status' => 'overdue',
            'customer_id' => 11,
            'deposit_order_id' => 4001,
            'currency' => 'EUR',
            'balance_amount' => 25050,
            'due_at_gmt' => '2026-09-01 10:00:00',
        ]);
        $schedules->insert([
            'uuid' => 'kpi-2',
            'status' => 'pending',
            'customer_id' => 12,
            'deposit_order_id' => 4002,
            'currency' => 'EUR',
            'balance_amount' => 14950,
            'due_at_gmt' => '2026-10-01 10:00:00',
        ]);
        // Paid schedule must not be counted in pending balances or attention notice.
        $schedules->insert([
            'uuid' => 'kpi-3',
            'status' => 'paid',
            'customer_id' => 13,
            'deposit_order_id' => 4003,
            'currency' => 'EUR',
            'balance_amount' => 99900,
            'due_at_gmt' => '2026-08-01 10:00:00',
        ]);

        $stats = $hooks->appendPendingBalancesStat([]);
        self::assertCount(1, $stats);
        self::assertSame(400.0, $stats[0]['current_count']);
        self::assertTrue($stats[0]['has_currency']);
        self::assertSame('EUR', $stats[0]['currency']);
        self::assertStringContainsString('status=active', (string) $stats[0]['url']);

        $notices = $hooks->appendAttentionNotice([]);
        self::assertCount(1, $notices);
        self::assertSame('fchub_payment_plans_attention', $notices[0]['id']);
        self::assertSame('warning', $notices[0]['type']);
        self::assertStringContainsString('1 payment plan schedule needs attention', (string) $notices[0]['html']);
        self::assertStringContainsString('status=attention', (string) $notices[0]['html']);
    }

    public function testShopCardBadgeHooksRenderDepositBadgeAndSuppressPastDueOrDisabledProducts(): void
    {
        $wpdb = new FakeWpdb();
        $productPlans = new ProductPlanConfigRepository($wpdb);

        foreach ([501, 502, 503] as $productId) {
            $wpdb->tables[$wpdb->prefix . 'fct_product_details'][] = [
                'post_id' => $productId,
                'min_price' => 50000,
                'max_price' => 50000,
                'variation_type' => 'simple',
            ];
        }

        $productPlans->save(501, PlanConfig::fromArray([
            'enabled' => true,
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-12-01',
            'late_purchase_policy' => 'pay_full_now',
        ])->toArray());
        $productPlans->save(502, PlanConfig::fromArray([
            'enabled' => true,
            'deposit_type' => 'percent',
            'deposit_percent' => 40,
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-08-01',
            'late_purchase_policy' => 'pay_full_now',
        ])->toArray());
        $productPlans->save(503, PlanConfig::fromArray([
            'enabled' => true,
            'deposit_type' => 'percent',
            'deposit_percent' => 40,
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-12-01',
            'late_purchase_policy' => 'pay_full_now',
        ])->toArray());

        $hooks = new ShopCardBadgeHooks(
            $productPlans,
            clock: new Clock(new DateTimeImmutable('2026-09-15 10:00:00', new DateTimeZone('UTC'))),
        );

        self::assertSame(
            ['fct-product-card', 'fct-has-payment-plan'],
            $hooks->addCardClasses(['fct-product-card'], ['product' => (object) ['ID' => 501]]),
        );
        ob_start();
        $hooks->renderBadge(['product' => (object) ['ID' => 501], 'current_price' => 50000]);
        self::assertStringContainsString('Deposit from 200.00 EUR', (string) ob_get_clean());

        // Past-due product with pay_full_now must be suppressed.
        self::assertSame(
            ['fct-product-card'],
            $hooks->addCardClasses(['fct-product-card'], ['product' => (object) ['ID' => 502]]),
        );
        ob_start();
        $hooks->renderBadge(['product' => (object) ['ID' => 502], 'current_price' => 50000]);
        self::assertSame('', (string) ob_get_clean());

        ob_start();
        $hooks->renderBadge(['product' => (object) ['ID' => 503], 'current_price' => 50000]);
        self::assertStringContainsString('40% deposit available', (string) ob_get_clean());

        self::assertSame(
            ['fct-product-card'],
            $hooks->addCardClasses(['fct-product-card'], ['product' => (object) ['ID' => 999]]),
        );

        // Batch preload: rendering badges for all enabled products executes O(1) queries (0 extra queries on subsequent cards).
        $wpdbBatch = new FakeWpdb();
        $batchRepo = new ProductPlanConfigRepository($wpdbBatch);
        foreach ([601, 602, 603] as $pid) {
            $wpdbBatch->tables[$wpdbBatch->prefix . 'fct_product_details'][] = [
                'post_id' => $pid,
                'min_price' => 10001,
                'max_price' => 20000,
                'variation_type' => 'simple_variations',
            ];
            $batchRepo->save($pid, PlanConfig::fromArray([
                'enabled' => true,
                'deposit_type' => 'percent',
                'deposit_percent' => 33,
                'due_rule_type' => 'fixed_date',
                'due_date' => '2026-12-01',
                'late_purchase_policy' => 'pay_full_now',
            ])->toArray());
        }
        $batchRepo->flushCache();
        set_transient(Constants::TRANSIENT_ENABLED_PRODUCTS, [601, 602, 603], 3600);

        $batchHooks = new ShopCardBadgeHooks(
            $batchRepo,
            clock: new Clock(new DateTimeImmutable('2026-09-15 10:00:00', new DateTimeZone('UTC'))),
        );

        // First card triggers O(1) batch preload; matches intdiv(10001 * 33, 100) = 3300 (33.00 EUR).
        self::assertSame('Deposit from 33.00 EUR', $batchHooks->badgeText(601));
        $queriesAfterFirst = count($wpdbBatch->preparedQueries);
        // Subsequent enabled cards execute 0 additional SQL queries when preloaded via isProductEnabled().
        $batchHooks->addCardClasses([], ['product' => (object) ['ID' => 602]]);
        $queriesAfterPreload = count($wpdbBatch->preparedQueries);
        self::assertSame('Deposit from 33.00 EUR', $batchHooks->badgeText(603));
        self::assertSame($queriesAfterPreload, count($wpdbBatch->preparedQueries));
        self::assertGreaterThanOrEqual($queriesAfterFirst, $queriesAfterPreload);
    }

    public function testCustomerMergeHooksRegisterTableIdempotentlyAndReassignOnlySourceCustomerSchedules(): void
    {
        $wpdb = new \wpdb();
        $schedules = new ScheduleRepository($wpdb);
        $hooks = new CustomerMergeHooks($wpdb, $schedules);

        $tables = $hooks->registerTransactionTable(['wp_fct_orders']);
        self::assertSame(['wp_fct_orders', 'wp_fchub_payment_plan_schedules'], $tables);
        self::assertSame($tables, $hooks->registerTransactionTable($tables));

        $table = $schedules->table();
        $wpdb->tables[$wpdb->prefix . 'fct_customers'] = [
            ['id' => 99, 'user_id' => 990],
            ['id' => 88, 'user_id' => 0],
        ];
        $wpdb->tables[$table] = [
            ['id' => 1, 'customer_id' => 10, 'user_id' => 100, 'deposit_order_id' => 101, 'updated_at_gmt' => '2026-09-01 00:00:00'],
            ['id' => 2, 'customer_id' => 10, 'user_id' => 100, 'deposit_order_id' => 102, 'updated_at_gmt' => '2026-09-01 00:00:00'],
            ['id' => 3, 'customer_id' => 25, 'user_id' => 250, 'deposit_order_id' => 103, 'updated_at_gmt' => '2026-09-01 00:00:00'],
        ];

        $hooks->moveCustomerSchedules([
            'from_customer_id' => 10,
            'to_customer_id' => 99,
        ]);

        self::assertSame(99, $wpdb->tables[$table][0]['customer_id']);
        self::assertSame(990, $wpdb->tables[$table][0]['user_id']);
        self::assertSame(99, $wpdb->tables[$table][1]['customer_id']);
        self::assertSame(990, $wpdb->tables[$table][1]['user_id']);
        self::assertSame(25, $wpdb->tables[$table][2]['customer_id']);
        self::assertSame(250, $wpdb->tables[$table][2]['user_id']);

        // Merging into a guest customer clears stale user_id to null to prevent IDOR.
        $hooks->moveCustomerSchedules([
            'from_customer_id' => 25,
            'to_customer_id' => 88,
        ]);
        self::assertSame(88, $wpdb->tables[$table][2]['customer_id']);
        self::assertNull($wpdb->tables[$table][2]['user_id']);
    }

    public function testModulesRegisterAllFluentCartIntegrationHooksAndOmitDeadSingleOrderWidget(): void
    {
        if (! defined('FLUENTCART_VERSION')) {
            define('FLUENTCART_VERSION', '2.3.5');
        }

        $GLOBALS['wpdb'] = new FakeWpdb();
        $container = new ServiceContainer();
        Services::register($container);

        (new CheckoutModule())->register($container);
        (new FluentCartIntegrationModule())->register($container);
        (new FrontendProductModule())->register($container);

        $registeredFilters = array_keys($GLOBALS['_fchub_payment_plans_test_filters'] ?? []);
        $registeredActions = array_keys($GLOBALS['_fchub_payment_plans_test_actions'] ?? []);

        self::assertNotContains('fluent_cart/widgets/single_order', $registeredFilters);
        self::assertContains('fluent_cart/widgets/single_order_page_main', $registeredFilters);
        self::assertContains('fluent_cart/widgets/customer_page_main', $registeredFilters);
        self::assertContains('fluent_cart/widgets/single_subscription_page', $registeredFilters);
        self::assertContains('fluent_cart/widgets/single_product_page', $registeredFilters);
        self::assertContains('fluent_cart/customer_dashboard_data', $registeredFilters);
        self::assertContains('fluent_cart/customer/subscription_details_section_parts', $registeredFilters);
        self::assertContains('fluent_cart/dashboard_stats', $registeredFilters);
        self::assertContains('fluent_cart/admin_notices', $registeredFilters);
        self::assertContains('fluent_cart/customer/recovery_transaction_tables', $registeredFilters);
        self::assertContains('fluent_cart/product/card_classes', $registeredFilters);
        self::assertContains('fluent_cart/orders_filter_options', $registeredFilters);

        self::assertContains('fluent_cart/email/order_entitlements', $registeredActions);
        self::assertContains('fluent_cart/customer_resources_moved', $registeredActions);
        self::assertContains('fluent_cart/product/group/after_price_block', $registeredActions);
        self::assertContains('fluent_cart/order_partially_refunded', $registeredActions);
    }
}
