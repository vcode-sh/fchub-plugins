<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\FluentCart;

use FChubPaymentPlans\FluentCart\AdminTableViewsHooks;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class AdminTableViewsHooksTest extends PluginTestCase
{
    public function testRegistersSavedViewsIdempotentlyForOrdersAndProductsTables(): void
    {
        $hooks = new AdminTableViewsHooks(new FakeWpdb());

        $initialConfig = [
            'order_table' => [
                'filters' => [],
                'saved_views' => [
                    ['id' => 1, 'slug' => 'existing-view', 'name' => 'Existing View'],
                ],
            ],
            'product_table' => [
                'filters' => [],
            ],
        ];

        $config = $hooks->registerSavedViews($initialConfig, []);

        self::assertCount(2, $config['order_table']['saved_views']);
        $ordersView = $config['order_table']['saved_views'][1];
        self::assertSame(AdminTableViewsHooks::ORDERS_VIEW_SLUG, $ordersView['slug']);
        self::assertSame('order_table', $ordersView['object_type']);
        self::assertTrue($ordersView['is_public']);
        self::assertSame(0, $ordersView['owner_id']);

        self::assertCount(1, $config['product_table']['saved_views']);
        $productsView = $config['product_table']['saved_views'][0];
        self::assertSame(AdminTableViewsHooks::PRODUCTS_VIEW_SLUG, $productsView['slug']);
        self::assertSame('product_table', $productsView['object_type']);
        self::assertTrue($productsView['is_public']);

        $deduplicated = $hooks->registerSavedViews($config, []);
        self::assertCount(2, $deduplicated['order_table']['saved_views']);
        self::assertCount(1, $deduplicated['product_table']['saved_views']);
    }

    public function testSavedViewStateIsOneShotAndFiltersOrdersAndProductsQueriesCorrectly(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->prefix = 'test_';
        $hooks = new AdminTableViewsHooks($wpdb);

        self::assertNull($hooks->resolveSavedView(null, [
            'slug' => 'other_view',
            'filter_name' => 'orders',
            'user_id' => 1,
        ]));

        // Orders saved view applies once and does not leak to subsequent queries.
        $resolvedOrders = $hooks->resolveSavedView(null, [
            'slug' => AdminTableViewsHooks::ORDERS_VIEW_SLUG,
            'filter_name' => 'orders',
            'user_id' => 1,
        ]);
        self::assertSame(AdminTableViewsHooks::ORDERS_VIEW_SLUG, $resolvedOrders['slug'] ?? null);

        $ordersQuery = $this->fakeQueryBuilder();
        $hooks->filterOrdersQuery($ordersQuery, ['activeView' => null]);
        self::assertCount(1, $ordersQuery->rawWheres);
        $orderSql = $ordersQuery->rawWheres[0]['sql'];
        self::assertStringContainsString('test_fct_order_meta', $orderSql);
        self::assertStringContainsString('test_fchub_payment_plan_schedules', $orderSql);
        self::assertStringContainsString('deposit_order_id', $orderSql);
        self::assertStringContainsString('balance_order_id', $orderSql);
        self::assertStringContainsString('native_renewal_order_id', $orderSql);
        self::assertSame([Constants::ORDER_META_ROLE], $ordersQuery->rawWheres[0]['bindings']);

        $nextOrdersQuery = $this->fakeQueryBuilder();
        $hooks->filterOrdersQuery($nextOrdersQuery, ['activeView' => null]);
        self::assertSame([], $nextOrdersQuery->rawWheres);

        // Direct activeView parameter also works without resolveSavedView.
        $directOrdersQuery = $this->fakeQueryBuilder();
        $hooks->filterOrdersQuery($directOrdersQuery, ['activeView' => AdminTableViewsHooks::ORDERS_VIEW_SLUG]);
        self::assertCount(1, $directOrdersQuery->rawWheres);

        // Products saved view checks enabled JSON flag and is also one-shot.
        $resolvedProducts = $hooks->resolveSavedView(null, [
            'slug' => AdminTableViewsHooks::PRODUCTS_VIEW_SLUG,
            'filter_name' => 'products',
            'user_id' => 1,
        ]);
        self::assertSame(AdminTableViewsHooks::PRODUCTS_VIEW_SLUG, $resolvedProducts['slug'] ?? null);

        $productsQuery = $this->fakeQueryBuilder();
        $hooks->filterProductsQuery($productsQuery, ['activeView' => null]);
        self::assertCount(1, $productsQuery->rawWheres);
        self::assertStringContainsString('test_fct_product_meta', $productsQuery->rawWheres[0]['sql']);
        self::assertStringContainsString('JSON_VALID', $productsQuery->rawWheres[0]['sql']);
        self::assertSame(
            [Constants::PRODUCT_META_OBJECT_TYPE, Constants::PRODUCT_META_KEY],
            $productsQuery->rawWheres[0]['bindings'],
        );

        $nextProductsQuery = $this->fakeQueryBuilder();
        $hooks->filterProductsQuery($nextProductsQuery, ['activeView' => null]);
        self::assertSame([], $nextProductsQuery->rawWheres);
    }

    public function testRegistersOrderFilterOptionsAndHandlesInclusionAndExclusionPredicates(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->prefix = 'fc_';
        $hooks = new AdminTableViewsHooks($wpdb);

        $filters = $hooks->registerOrderFilterOptions([
            'status' => ['label' => 'Status', 'value' => 'status'],
        ]);

        self::assertArrayHasKey('status', $filters);
        self::assertArrayHasKey('payment_plan', $filters);
        $child = $filters['payment_plan']['children'][0];
        self::assertSame('has_payment_plan', $child['value']);
        self::assertTrue($child['is_only_in']);
        self::assertSame(['yes' => 'Yes', 'no' => 'No'], $child['options']);
        self::assertIsCallable($child['callback']);

        $callback = $child['callback'];

        // Truth table:
        // in + yes      -> EXISTS
        // in + no       -> NOT EXISTS
        // not_in + yes  -> NOT EXISTS
        // not_in + no   -> EXISTS
        $cases = [
            ['operator' => 'in', 'value' => 'yes', 'expectNot' => false],
            ['operator' => 'in', 'value' => ['yes'], 'expectNot' => false],
            ['operator' => 'in', 'value' => 'no', 'expectNot' => true],
            ['operator' => 'not_in', 'value' => 'yes', 'expectNot' => true],
            ['operator' => 'not_in', 'value' => 'no', 'expectNot' => false],
            ['operator' => 'not_contains', 'value' => 'yes', 'expectNot' => true],
        ];

        foreach ($cases as $case) {
            $query = $this->fakeQueryBuilder();
            $callback($query, ['operator' => $case['operator'], 'value' => $case['value']]);

            self::assertCount(1, $query->rawWheres, 'Expected single predicate for ' . $case['operator']);
            $sql = $query->rawWheres[0]['sql'];
            self::assertStringContainsString('fc_fct_order_meta', $sql);
            self::assertStringContainsString('fc_fchub_payment_plan_schedules', $sql);
            self::assertSame([Constants::ORDER_META_ROLE], $query->rawWheres[0]['bindings']);

            if ($case['expectNot']) {
                self::assertStringStartsWith('NOT (', $sql);
            } else {
                self::assertStringStartsWith('(', $sql);
                self::assertStringNotContainsString('NOT (', $sql);
            }
        }

        // Empty or unrecognized values must be safe no-ops.
        foreach (['', [], 'maybe', null] as $invalid) {
            $noopQuery = $this->fakeQueryBuilder();
            $callback($noopQuery, ['operator' => 'in', 'value' => $invalid]);
            self::assertSame([], $noopQuery->rawWheres);
        }
    }

    private function fakeQueryBuilder(): object
    {
        return new class {
            /** @var list<array{sql: string, bindings: array<int, mixed>}> */
            public array $rawWheres = [];

            /** @param array<int, mixed> $bindings */
            public function whereRaw(string $sql, array $bindings = []): self
            {
                $this->rawWheres[] = [
                    'sql' => $sql,
                    'bindings' => $bindings,
                ];

                return $this;
            }
        };
    }
}
