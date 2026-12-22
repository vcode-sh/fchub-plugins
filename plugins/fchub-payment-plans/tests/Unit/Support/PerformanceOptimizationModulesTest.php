<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Bootstrap\Modules\AdminModule;
use FChubPaymentPlans\Bootstrap\Modules\CheckoutDisplayModule;
use FChubPaymentPlans\Bootstrap\Modules\CheckoutModule;
use FChubPaymentPlans\Bootstrap\Modules\DatabaseModule;
use FChubPaymentPlans\Bootstrap\Modules\FluentCartIntegrationModule;
use FChubPaymentPlans\Bootstrap\Modules\FrontendProductModule;
use FChubPaymentPlans\Bootstrap\Plugin;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Bootstrap\Services;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;
use FChubPaymentPlans\FluentCart\AdminTableViewsHooks;
use FChubPaymentPlans\FluentCart\BalanceCompletionHooks;
use FChubPaymentPlans\FluentCart\CheckoutLineItemDisplayHooks;
use FChubPaymentPlans\FluentCart\CheckoutProjectionHooks;
use FChubPaymentPlans\FluentCart\CustomerDashboardHooks;
use FChubPaymentPlans\FluentCart\CustomerMergeHooks;
use FChubPaymentPlans\FluentCart\CustomerPortalEndpoint;
use FChubPaymentPlans\FluentCart\DashboardStatsHooks;
use FChubPaymentPlans\FluentCart\DepositScheduleHooks;
use FChubPaymentPlans\FluentCart\GuestBalanceReceiptHooks;
use FChubPaymentPlans\FluentCart\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\FluentCart\NativeRenewalHooks;
use FChubPaymentPlans\FluentCart\OrderEmailEntitlementsHooks;
use FChubPaymentPlans\FluentCart\OrderWidgets;
use FChubPaymentPlans\FluentCart\ProductPageHooks;
use FChubPaymentPlans\FluentCart\ProductPagePanelRenderer;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\FluentCart\ProductPageSelection;
use FChubPaymentPlans\FluentCart\ShopCardBadgeHooks;
use FChubPaymentPlans\FluentCart\SmartCodeHooks;
use FChubPaymentPlans\Http\Controllers\ScheduleController;
use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Storage\AttemptRepository;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\Api\FluentCartGeneralApi;

final class PerformanceOptimizationModulesTest extends PluginTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! defined('FLUENTCART_VERSION')) {
            define('FLUENTCART_VERSION', '2.3.5');
        }

        Plugin::reset();
    }

    protected function tearDown(): void
    {
        Plugin::reset();
        unset(
            $GLOBALS['_fchub_payment_plans_test_is_admin'],
            $GLOBALS['_fchub_payment_plans_test_doing_ajax'],
            $_GET['fluent-cart'],
        );
        parent::tearDown();
    }

    public function testLazyModulesInstantiateZeroServicesOnRegistrationAndResolveOnlyTriggeredHookService(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;

        $baseContainer = new ServiceContainer();
        Services::register($baseContainer);
        (new FluentCartIntegrationModule())->services($baseContainer);

        $instantiated = [];
        $trackedServices = [
            CheckoutProjectionHooks::class,
            DepositScheduleHooks::class,
            NativeRenewalHooks::class,
            BalanceCompletionHooks::class,
            NativeBalancePaymentLinkGuard::class,
            GuestBalanceReceiptHooks::class,
            CustomerPortalEndpoint::class,
            OrderWidgets::class,
            OrderEmailEntitlementsHooks::class,
            CustomerDashboardHooks::class,
            DashboardStatsHooks::class,
            CustomerMergeHooks::class,
            SmartCodeHooks::class,
            AdminTableViewsHooks::class,
            ProductPageHooks::class,
            ProductPagePreviewBuilder::class,
            ShopCardBadgeHooks::class,
            ProductPlanConfigRepository::class,
        ];

        $spyContainer = new ServiceContainer();
        foreach ($trackedServices as $serviceId) {
            $spyContainer->set($serviceId, static function () use ($baseContainer, $serviceId, &$instantiated): object {
                $instantiated[$serviceId] = ($instantiated[$serviceId] ?? 0) + 1;

                return $baseContainer->get($serviceId);
            });
        }

        (new CheckoutModule())->register($spyContainer);
        (new FluentCartIntegrationModule())->register($spyContainer);
        (new FrontendProductModule())->register($spyContainer);

        // Zero services may be resolved at plugins_loaded / module registration time.
        self::assertSame([], $instantiated);

        // Dead legacy single_order filter must not be registered.
        self::assertArrayNotHasKey('fluent_cart/widgets/single_order', $GLOBALS['_fchub_payment_plans_test_filters'] ?? []);

        // Firing a single hook resolves ONLY its owning service and leaves all others untouched.
        $filters = apply_filters('fluent_cart/orders_filter_options', []);
        self::assertArrayHasKey('payment_plan', $filters);
        self::assertSame([AdminTableViewsHooks::class => 1], $instantiated);
    }

    public function testFrontendProductModuleSkipsAssetsWhenNoPlansEnabledAndEnqueuesWhenEnabled(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        $GLOBALS['_fchub_payment_plans_test_is_admin'] = false;

        $repository = new ProductPlanConfigRepository($wpdb);
        $container = $this->frontendContainer($repository);

        (new FrontendProductModule())->register($container);
        do_action('wp_enqueue_scripts');

        self::assertArrayHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_registered_styles']);
        self::assertSame(
            FCHUB_PAYMENT_PLANS_VERSION,
            $GLOBALS['_fchub_payment_plans_test_registered_styles']['fchub-payment-plans-product-page']['ver'],
        );
        self::assertArrayNotHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_styles']);
        self::assertArrayNotHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_scripts']);
        self::assertArrayNotHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_inline_scripts']);

        // Enable a product plan -> invalidates transient, still skips non-storefront WP pages.
        $wpdb->tables['wp_fct_product_details'] = [[
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
            'default_variation_id' => 433,
        ]];
        $wpdb->tables['wp_fct_product_variations'] = [[
            'id' => 433,
            'post_id' => 596,
            'item_price' => 180000,
            'payment_type' => 'onetime',
            'item_status' => 'active',
        ]];
        $repository->save(596, $this->enabledConfig());

        $queriesBeforeNonStorefront = count($wpdb->preparedQueries);
        do_action('wp_enqueue_scripts');
        self::assertSame($queriesBeforeNonStorefront, count($wpdb->preparedQueries));
        self::assertArrayNotHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_scripts']);

        // Storefront context enqueues assets and inline config.
        $_GET['fluent-cart'] = 'shop';
        do_action('wp_enqueue_scripts');

        self::assertArrayHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_styles']);
        self::assertArrayHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_scripts']);
        $inline = $GLOBALS['_fchub_payment_plans_test_inline_scripts']['fchub-payment-plans-product-page'][0]['data'] ?? '';
        self::assertStringContainsString('"enabledProductIds":[596]', $inline);
        self::assertStringContainsString('"shopCardChoices":{"433":596}', $inline);

        self::assertNotFalse(get_transient(Constants::TRANSIENT_ENABLED_PRODUCTS));
        self::assertNotFalse(get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES));

        do_action('fluent_cart/product_updated', []);

        self::assertFalse(get_transient(Constants::TRANSIENT_ENABLED_PRODUCTS));
        self::assertFalse(get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES));

        // Trashing or deleting a product also invalidates transients.
        set_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES, ['433' => 596], 600);
        do_action('trashed_post', 596);
        self::assertFalse(get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES));

        set_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES, ['433' => 596], 600);
        do_action('before_delete_post', 596);
        self::assertFalse(get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES));
    }

    public function testFrontendProductModuleRegistersHandlesBeforeInlineScriptWhenBlockRenderFiresBeforeWpEnqueueScripts(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        $GLOBALS['_fchub_payment_plans_test_is_admin'] = false;
        $wpdb->tables['wp_fct_product_details'] = [[
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
            'default_variation_id' => 433,
        ]];
        $wpdb->tables['wp_fct_product_variations'] = [[
            'id' => 433,
            'post_id' => 596,
            'item_price' => 180000,
            'payment_type' => 'onetime',
            'item_status' => 'active',
        ]];
        $repository = new ProductPlanConfigRepository($wpdb);
        $repository->save(596, $this->enabledConfig());

        $container = $this->frontendContainer($repository);
        (new FrontendProductModule())->register($container);

        // Simulate FSE block theme: render_block fires during do_blocks() BEFORE wp_enqueue_scripts.
        apply_filters('render_block_fluent-cart/buy-section', '<div class="fct_buy_section"></div>', []);

        self::assertArrayHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_registered_scripts']);
        self::assertArrayHasKey('fchub-payment-plans-product-page', $GLOBALS['_fchub_payment_plans_test_scripts']);
        $inline = $GLOBALS['_fchub_payment_plans_test_inline_scripts']['fchub-payment-plans-product-page'][0]['data'] ?? '';
        self::assertStringContainsString('window.fchubPaymentPlansFrontend', $inline);
        self::assertStringContainsString('"enabledProductIds":[596]', $inline);
    }

    public function testShopCardChoiceTransientCapsTtlToUpcomingDueDateCutoffAndDatabaseModuleSkipsAjax(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        $wpdb->tables['wp_fct_product_details'] = [[
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
            'default_variation_id' => 433,
        ]];
        $wpdb->tables['wp_fct_product_variations'] = [[
            'id' => 433,
            'post_id' => 596,
            'item_price' => 180000,
            'payment_type' => 'onetime',
            'item_status' => 'active',
        ]];
        $repository = new ProductPlanConfigRepository($wpdb);
        $config = $this->enabledConfig();
        $config['due_date'] = '2026-05-06';
        $config['timezone'] = 'UTC';
        $repository->save(596, $config);

        // Now is 2026-05-05 23:45:00 UTC -> fixed_date cutoff at 2026-05-06 00:00:00 UTC (900 seconds away).
        $builder = new ProductPagePreviewBuilder(
            $repository,
            new ProductPlanResolver($repository),
            new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
            new MerchantTextResolver(),
            new Clock(new DateTimeImmutable('2026-05-05 23:45:00', new DateTimeZone('UTC'))),
            new MoneyFormatter(),
            new PluginSettingsRepository(),
            new ProductPageSelection(),
        );
        $builder->shopCardChoiceMap();
        $ttl = $GLOBALS['_fchub_payment_plans_test_transient_ttls'][Constants::TRANSIENT_SHOP_CARD_CHOICES] ?? 0;
        self::assertGreaterThanOrEqual(60, $ttl);
        self::assertLessThan(3600, $ttl);

        // DatabaseModule skips migrate() during admin-ajax.php requests.
        $container = new ServiceContainer();
        Services::register($container);
        (new DatabaseModule())->register($container);
        $GLOBALS['_fchub_payment_plans_test_doing_ajax'] = true;
        do_action('admin_init');
        self::assertSame([], $GLOBALS['_fchub_payment_plans_test_dbdelta'] ?? []);
    }

    public function testShopCardChoiceMapUsesTransientAndSettingsSaveInvalidatesIt(): void
    {
        $wpdb = new FakeWpdb();
        $wpdb->tables['wp_fct_product_details'] = [[
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
            'default_variation_id' => 433,
        ]];
        $wpdb->tables['wp_fct_product_variations'] = [[
            'id' => 433,
            'post_id' => 596,
            'item_price' => 180000,
            'payment_type' => 'onetime',
            'item_status' => 'active',
        ]];
        $repository = new ProductPlanConfigRepository($wpdb);
        $repository->save(596, $this->enabledConfig());
        $settings = new PluginSettingsRepository();
        $builder = $this->previewBuilder($repository, $settings);

        self::assertSame(['433' => 596], $builder->shopCardChoiceMap());

        $queriesAfterFirst = count($wpdb->preparedQueries);
        self::assertSame(['433' => 596], $builder->shopCardChoiceMap());
        self::assertSame($queriesAfterFirst, count($wpdb->preparedQueries));

        $settings->save(['allow_full_payment_upfront' => false]);
        self::assertFalse(get_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES));
        self::assertSame([], $builder->shopCardChoiceMap());
    }

    public function testCheckoutModuleDefersCustomerPortalRegistrationToInitAndRegistersStylesLazily(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['_fchub_payment_plans_test_is_admin'] = false;
        $container = new ServiceContainer();
        Services::register($container);

        (new CheckoutModule())->register($container);
        (new CheckoutDisplayModule())->register($container);

        self::assertArrayNotHasKey('payment-plans', FluentCartGeneralApi::$customerDashboardEndpoints);

        do_action('init');
        self::assertArrayHasKey('payment-plans', FluentCartGeneralApi::$customerDashboardEndpoints);

        do_action('wp_enqueue_scripts');
        self::assertArrayHasKey('fchub-payment-plans-frontend', $GLOBALS['_fchub_payment_plans_test_registered_styles']);
        self::assertSame(
            FCHUB_PAYMENT_PLANS_VERSION,
            $GLOBALS['_fchub_payment_plans_test_registered_styles']['fchub-payment-plans-frontend']['ver'],
        );
        self::assertArrayHasKey('fchub-payment-plans-checkout-display', $GLOBALS['_fchub_payment_plans_test_registered_styles']);
        self::assertArrayNotHasKey('fchub-payment-plans-frontend', $GLOBALS['_fchub_payment_plans_test_styles']);
        self::assertArrayNotHasKey('fchub-payment-plans-checkout-display', $GLOBALS['_fchub_payment_plans_test_styles']);

        $lineItemHooks = $container->get(CheckoutLineItemDisplayHooks::class);
        self::assertInstanceOf(CheckoutLineItemDisplayHooks::class, $lineItemHooks);
        ob_start();
        $lineItemHooks->renderPaymentPlanMeta([
            'item' => [
                'other_info' => [
                    'fchub_payment_plan_projected' => 'yes',
                    'fchub_payment_plan' => [
                        'currency' => 'EUR',
                        'balance_amount' => 25000,
                        'due_at_local' => '2026-09-15 00:00:00',
                        'due_timezone' => 'Europe/Warsaw',
                    ],
                ],
            ],
        ]);
        ob_end_clean();

        self::assertArrayHasKey('fchub-payment-plans-checkout-display', $GLOBALS['_fchub_payment_plans_test_styles']);
    }

    public function testPluginLoadsFluentCartMenuFiltersOnRestRequestsWithoutAdminAppOrFooterScripts(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['_fchub_payment_plans_test_is_admin'] = false;
        $_SERVER['REQUEST_URI'] = '/wp-json/fluent-cart/v2/products/10/pricing?with[]=product_menu';

        Plugin::boot();

        self::assertArrayHasKey('fluent_cart/product_admin_items', $GLOBALS['_fchub_payment_plans_test_filters']);
        self::assertArrayHasKey('fluent_cart/order_partially_refunded', $GLOBALS['_fchub_payment_plans_test_actions']);
        self::assertArrayNotHasKey('fluent_cart/loading_app', $GLOBALS['_fchub_payment_plans_test_actions']);

        $container = new ServiceContainer();
        (new AdminModule())->register($container);
        self::assertArrayNotHasKey('admin_footer', $GLOBALS['_fchub_payment_plans_test_actions']);
    }

    public function testScheduleControllerIndexPrimesProductPostCaches(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $schedules->insert([
            'uuid' => 'sched-1',
            'customer_id' => 1,
            'deposit_order_id' => 101,
            'product_id' => 55,
            'variation_id' => 10,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);
        $schedules->insert([
            'uuid' => 'sched-2',
            'customer_id' => 2,
            'deposit_order_id' => 102,
            'product_id' => 77,
            'variation_id' => 11,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-16 07:30:00',
            'due_at_local' => '2026-09-16 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);

        $events = new EventRepository($wpdb);
        $attempts = new AttemptRepository($wpdb);
        $policy = new BalanceOrderSchedulePolicy();
        $links = new BalanceOrderLinkService($schedules, $policy);
        $factory = new NativeBalanceOrderFactory($schedules, $attempts, $events, links: $links, policy: $policy);
        $recovery = new ScheduleRecoveryService($schedules, $events, new RetryPlanner(), $factory, $links, $policy);
        $controller = new ScheduleController($schedules, $recovery);

        $response = $controller->index(new \WP_REST_Request(params: ['limit' => 20]));

        self::assertCount(2, $response['data']['schedules']);
        self::assertSame([[55, 77]], $GLOBALS['_fchub_payment_plans_test_primed_posts']);
    }

    private function frontendContainer(ProductPlanConfigRepository $repository): ServiceContainer
    {
        $selection = new ProductPageSelection();
        $previewBuilder = $this->previewBuilder($repository, new PluginSettingsRepository(), $selection);
        $container = new ServiceContainer();
        $container->set(ProductPlanConfigRepository::class, static fn (): ProductPlanConfigRepository => $repository);
        $container->set(ProductPagePreviewBuilder::class, static fn (): ProductPagePreviewBuilder => $previewBuilder);
        $container->set(ProductPageHooks::class, static fn (): ProductPageHooks => new ProductPageHooks(
            $previewBuilder,
            new ProductPagePanelRenderer(),
            $selection,
        ));

        return $container;
    }

    private function previewBuilder(
        ProductPlanConfigRepository $repository,
        PluginSettingsRepository $settings,
        ?ProductPageSelection $selection = null,
    ): ProductPagePreviewBuilder {
        return new ProductPagePreviewBuilder(
            $repository,
            new ProductPlanResolver($repository),
            new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
            new MerchantTextResolver(),
            new Clock(new DateTimeImmutable('2026-05-05 10:00:00', new DateTimeZone('UTC'))),
            new MoneyFormatter(),
            $settings,
            $selection ?? new ProductPageSelection(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function enabledConfig(): array
    {
        return [
            'enabled' => true,
            'label' => 'Workshop deposit',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-08-01',
            'timezone' => 'Europe/Warsaw',
            'late_purchase_policy' => 'pay_full_now',
            'deposit_type' => 'fixed',
            'deposit_amount' => 50000,
            'balance_type' => 'remaining',
            'collection_mode' => 'manual_only',
            'native_bill_times' => 1,
            'texts' => [
                'default_locale' => 'en_US',
                'label' => ['en_US' => 'Workshop deposit'],
                'checkout_disclosure' => ['en_US' => 'Pay a deposit today. The remaining balance is due later.'],
                'consent_text' => ['en_US' => 'Consent copy.'],
            ],
        ];
    }
}
