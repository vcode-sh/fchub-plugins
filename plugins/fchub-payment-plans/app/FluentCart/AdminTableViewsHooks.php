<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;

/**
 * Registers one-click saved views on FluentCart's Orders and Products admin tables
 * and applies the corresponding SQL predicates when those views are active.
 */
final class AdminTableViewsHooks
{
    public const ORDERS_VIEW_SLUG = 'fchub_payment_plan_orders';
    public const PRODUCTS_VIEW_SLUG = 'fchub_payment_plans';
    public const ORDER_FILTER_GROUP = 'payment_plan';
    public const ORDER_FILTER_PROPERTY = 'has_payment_plan';

    /** @var array<string, string|null> */
    private array $activeResolvedViews = [
        'orders' => null,
        'products' => null,
    ];

    public function __construct(
        private readonly ?\wpdb $wpdb = null,
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/admin_table_saved_views', [$this, 'registerSavedViews'], 10, 2);
        add_filter('fluent_cart/filter_resolve_saved_view', [$this, 'resolveSavedView'], 10, 2);
        add_filter('fluent_cart/orders_list_filter_query', [$this, 'filterOrdersQuery'], 10, 2);
        add_filter('fluent_cart/products_list_filter_query', [$this, 'filterProductsQuery'], 10, 2);
        add_filter('fluent_cart/orders_filter_options', [$this, 'registerOrderFilterOptions'], 10, 1);
    }

    /**
     * Registers a "Payment Plan" advanced filter group on FluentCart's Orders table
     * (consumed by FluentCart Pro Advanced Filters and Source Report filters).
     *
     * @param mixed $options
     * @return array<string, mixed>
     */
    public function registerOrderFilterOptions(mixed $options): array
    {
        $filters = is_array($options) ? $options : [];

        $filters[self::ORDER_FILTER_GROUP] = [
            'label' => __('Payment Plan', Constants::TEXT_DOMAIN),
            'value' => self::ORDER_FILTER_GROUP,
            'children' => [
                [
                    'label' => __('Payment Plan Order', Constants::TEXT_DOMAIN),
                    'value' => self::ORDER_FILTER_PROPERTY,
                    'filter_type' => 'custom',
                    'type' => 'selections',
                    'options' => [
                        'yes' => __('Yes', Constants::TEXT_DOMAIN),
                        'no' => __('No', Constants::TEXT_DOMAIN),
                    ],
                    'is_multiple' => false,
                    'is_only_in' => true,
                    'callback' => function (mixed $query, mixed $item): void {
                        $this->applyOrderPaymentPlanFilter($query, $item);
                    },
                ],
            ],
        ];

        return $filters;
    }

    /**
     * @param mixed $tableConfig
     * @param mixed $args
     * @return array<string, mixed>
     */
    public function registerSavedViews(mixed $tableConfig, mixed $args = []): array
    {
        unset($args);

        $config = is_array($tableConfig) ? $tableConfig : [];

        $config = $this->appendSavedView($config, 'order_table', $this->ordersSavedView());
        $config = $this->appendSavedView($config, 'product_table', $this->productsSavedView());

        return $config;
    }

    /**
     * @param mixed $resolvedView
     * @param mixed $args
     */
    public function resolveSavedView(mixed $resolvedView, mixed $args = []): mixed
    {
        if (! is_array($args)) {
            return $resolvedView;
        }

        $slug = is_scalar($args['slug'] ?? null) ? trim((string) $args['slug']) : '';
        $filterName = is_scalar($args['filter_name'] ?? null) ? trim((string) $args['filter_name']) : '';

        if ($filterName === 'orders') {
            if ($slug === self::ORDERS_VIEW_SLUG) {
                $this->activeResolvedViews['orders'] = self::ORDERS_VIEW_SLUG;

                return $this->ordersSavedView();
            }

            $this->activeResolvedViews['orders'] = null;

            return $resolvedView;
        }

        if ($filterName === 'products') {
            if ($slug === self::PRODUCTS_VIEW_SLUG) {
                $this->activeResolvedViews['products'] = self::PRODUCTS_VIEW_SLUG;

                return $this->productsSavedView();
            }

            $this->activeResolvedViews['products'] = null;

            return $resolvedView;
        }

        return $resolvedView;
    }

    /**
     * Filters FluentCart's Orders table query to orders linked to a payment plan
     * schedule or carrying the payment-plan order role meta key.
     *
     * @param mixed $query
     * @param mixed $filterData
     */
    public function filterOrdersQuery(mixed $query, mixed $filterData = []): mixed
    {
        $isActive = $this->consumeActiveView('orders', self::ORDERS_VIEW_SLUG, $filterData);
        if (! $isActive || ! is_object($query) || ! method_exists($query, 'whereRaw')) {
            return $query;
        }

        $this->applyPaymentPlanOrderPredicate($query, false);

        return $query;
    }

    /**
     * Filters FluentCart's Products table query to products with an enabled payment
     * plan stored in fct_product_meta.
     *
     * @param mixed $query
     * @param mixed $filterData
     */
    public function filterProductsQuery(mixed $query, mixed $filterData = []): mixed
    {
        $isActive = $this->consumeActiveView('products', self::PRODUCTS_VIEW_SLUG, $filterData);
        if (! $isActive || ! is_object($query) || ! method_exists($query, 'whereRaw')) {
            return $query;
        }

        $prefix = $this->tablePrefix();
        $postsTable = $prefix . 'posts';
        $productMetaTable = $prefix . 'fct_product_meta';

        $sql = "EXISTS ("
            . "SELECT 1 FROM {$productMetaTable} AS fchub_pp_pm"
            . " WHERE fchub_pp_pm.object_id = {$postsTable}.ID"
            . " AND fchub_pp_pm.object_type = ?"
            . " AND fchub_pp_pm.meta_key = ?"
            . " AND JSON_VALID(fchub_pp_pm.meta_value)"
            . " AND JSON_UNQUOTE(JSON_EXTRACT(fchub_pp_pm.meta_value, '$.enabled')) IN ('true', '1')"
            . ")";

        $query->whereRaw($sql, [
            Constants::PRODUCT_META_OBJECT_TYPE,
            Constants::PRODUCT_META_KEY,
        ]);

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    public function ordersSavedView(): array
    {
        return [
            'id' => self::ORDERS_VIEW_SLUG,
            'object_type' => 'order_table',
            'slug' => self::ORDERS_VIEW_SLUG,
            'name' => __('Payment Plan Orders', Constants::TEXT_DOMAIN),
            'description' => __('Orders linked to a payment plan schedule.', Constants::TEXT_DOMAIN),
            'query_params' => [],
            'is_public' => true,
            'owner_id' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function productsSavedView(): array
    {
        return [
            'id' => self::PRODUCTS_VIEW_SLUG,
            'object_type' => 'product_table',
            'slug' => self::PRODUCTS_VIEW_SLUG,
            'name' => __('Payment Plans', Constants::TEXT_DOMAIN),
            'description' => __('Products with an enabled payment plan.', Constants::TEXT_DOMAIN),
            'query_params' => [],
            'is_public' => true,
            'owner_id' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $view
     * @return array<string, mixed>
     */
    private function appendSavedView(array $config, string $tableKey, array $view): array
    {
        $table = is_array($config[$tableKey] ?? null) ? $config[$tableKey] : [];
        $views = is_array($table['saved_views'] ?? null) ? $table['saved_views'] : [];

        foreach ($views as $existing) {
            if (is_array($existing) && ($existing['slug'] ?? null) === $view['slug']) {
                $table['saved_views'] = $views;
                $config[$tableKey] = $table;

                return $config;
            }
        }

        $views[] = $view;
        $table['saved_views'] = $views;
        $config[$tableKey] = $table;

        return $config;
    }

    private function consumeActiveView(string $filterName, string $expectedSlug, mixed $filterData): bool
    {
        $resolved = $this->activeResolvedViews[$filterName] ?? null;
        $this->activeResolvedViews[$filterName] = null;

        if ($resolved === $expectedSlug) {
            return true;
        }

        return is_array($filterData) && ($filterData['activeView'] ?? null) === $expectedSlug;
    }

    private function applyOrderPaymentPlanFilter(mixed $query, mixed $item): void
    {
        if (! is_object($query) || ! method_exists($query, 'whereRaw') || ! is_array($item)) {
            return;
        }

        $value = $item['value'] ?? '';
        $selected = is_array($value)
            ? (is_scalar($value[0] ?? null) ? strtolower(trim((string) $value[0])) : '')
            : (is_scalar($value) ? strtolower(trim((string) $value)) : '');

        if ($selected !== 'yes' && $selected !== 'no') {
            return;
        }

        $operator = is_scalar($item['operator'] ?? null) ? strtolower(trim((string) $item['operator'])) : 'in';
        $isExclusionOperator = in_array($operator, ['not_in', 'not_contains', 'not_in_all'], true);
        $negate = ($selected === 'no') !== $isExclusionOperator;

        $this->applyPaymentPlanOrderPredicate($query, $negate);
    }

    private function applyPaymentPlanOrderPredicate(object $query, bool $negate): void
    {
        if (! method_exists($query, 'whereRaw')) {
            return;
        }

        $prefix = $this->tablePrefix();
        $ordersTable = $prefix . 'fct_orders';
        $orderMetaTable = $prefix . 'fct_order_meta';
        $schedulesTable = $prefix . 'fchub_payment_plan_schedules';

        $predicate = "(EXISTS ("
            . "SELECT 1 FROM {$orderMetaTable} AS fchub_pp_om"
            . " WHERE fchub_pp_om.order_id = {$ordersTable}.id"
            . " AND fchub_pp_om.meta_key = ?"
            . ") OR EXISTS ("
            . "SELECT 1 FROM {$schedulesTable} AS fchub_pp_s"
            . " WHERE fchub_pp_s.deposit_order_id = {$ordersTable}.id"
            . " OR fchub_pp_s.balance_order_id = {$ordersTable}.id"
            . " OR fchub_pp_s.native_renewal_order_id = {$ordersTable}.id"
            . "))";

        $query->whereRaw($negate ? "NOT {$predicate}" : $predicate, [Constants::ORDER_META_ROLE]);
    }

    private function tablePrefix(): string
    {
        if ($this->wpdb instanceof \wpdb) {
            return $this->wpdb->prefix;
        }

        global $wpdb;

        return $wpdb instanceof \wpdb ? $wpdb->prefix : 'wp_';
    }
}
