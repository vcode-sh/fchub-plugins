<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Http;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Config\PlanConfigValidator;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\FluentCart\ProductPagePanelRenderer;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\FluentCart\ProductPageSelection;
use FChubPaymentPlans\Http\Controllers\ProductPagePreviewController;
use FChubPaymentPlans\Http\Controllers\ProductPlanController;
use FChubPaymentPlans\Http\Controllers\SettingsController;
use FChubPaymentPlans\Http\RestRouteRegistrar;
use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class ProductPageSettingsHttpTest extends PluginTestCase
{
    public function testSettingsRouteRequiresAdminPermissionWhilePreviewRouteIsPublic(): void
    {
        $registrar = new RestRouteRegistrar(
            new ProductPlanController(new ProductPlanConfigRepository(), new PlanConfigValidator()),
            null,
            null,
            new SettingsController(new PluginSettingsRepository()),
            $this->previewController(),
        );
        $registrar->register();

        $settingsRoute = $GLOBALS['_fchub_payment_plans_test_routes'][Constants::REST_NAMESPACE . '/settings'];
        $previewRoute = $GLOBALS['_fchub_payment_plans_test_routes'][Constants::REST_NAMESPACE . '/product-preview/(?P<product_id>\d+)'];

        self::assertSame(['GET', 'PUT'], array_column($settingsRoute, 'methods'));
        self::assertSame('GET', $previewRoute[0]['methods']);

        // Unauthorized user blocked on settings PUT.
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;
        $denied = ($settingsRoute[1]['permission_callback'])(new \WP_REST_Request(headers: ['X-WP-Nonce' => 'nonce-wp_rest']));
        self::assertInstanceOf(\WP_Error::class, $denied);
        self::assertSame(403, $denied->get_error_data()['status']);
    }

    public function testSettingsControllerRoundTripsUpfrontToggle(): void
    {
        $controller = new SettingsController(new PluginSettingsRepository());

        self::assertTrue($controller->show()['data']['allow_full_payment_upfront']);

        $disabled = $controller->update(new \WP_REST_Request(params: [
            'settings' => ['allow_full_payment_upfront' => false],
        ]));
        self::assertFalse($disabled['data']['allow_full_payment_upfront']);
        self::assertFalse($controller->show()['data']['allow_full_payment_upfront']);

        $enabled = $controller->update(new \WP_REST_Request(params: [
            'settings' => ['allow_full_payment_upfront' => true],
        ]));
        self::assertTrue($enabled['data']['allow_full_payment_upfront']);
    }

    public function testPreviewControllerExcludesSubscriptionAndTooCheapVariationsAndHandlesUnconfiguredProducts(): void
    {
        $controller = $this->previewController();

        $valid = $controller->show(new \WP_REST_Request(params: ['product_id' => 596, 'variation_id' => 433]));
        self::assertTrue($valid['data']['enabled']);
        self::assertSame(596, $valid['data']['product_id']);
        self::assertSame(433, $valid['data']['variation_id']);
        self::assertArrayHasKey('433', $valid['data']['variations']);
        self::assertStringContainsString('data-fchub-plan-variations', $valid['data']['html']);

        // Subscription variation (434) and variation cheaper than deposit (435) are excluded.
        $subscriptionSelected = $controller->show(new \WP_REST_Request(params: ['product_id' => 596, 'variation_id' => 434]));
        self::assertTrue($subscriptionSelected['data']['enabled']);
        self::assertFalse($subscriptionSelected['data']['active_variation_enabled']);
        self::assertArrayHasKey('433', $subscriptionSelected['data']['variations']);
        self::assertArrayNotHasKey('434', $subscriptionSelected['data']['variations']);
        self::assertArrayNotHasKey('435', $subscriptionSelected['data']['variations']);

        // Unconfigured product returns disabled preview without rendered HTML.
        $unconfigured = $controller->show(new \WP_REST_Request(params: ['product_id' => 9999]));
        self::assertFalse($unconfigured['data']['enabled']);
        self::assertArrayNotHasKey('html', $unconfigured['data']);
    }

    public function testPreviewControllerHidesUnpublishedProductsFromNonPrivilegedCallers(): void
    {
        $controller = $this->previewController();
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;

        foreach (['draft', 'private', false] as $status) {
            $GLOBALS['_fchub_payment_plans_test_post_statuses'][596] = $status;
            $hidden = $controller->show(new \WP_REST_Request(params: ['product_id' => 596, 'variation_id' => 433]));
            self::assertSame(['enabled' => false], $hidden['data']);
        }

        // Published product remains accessible to public callers.
        $GLOBALS['_fchub_payment_plans_test_post_statuses'][596] = 'publish';
        $published = $controller->show(new \WP_REST_Request(params: ['product_id' => 596, 'variation_id' => 433]));
        self::assertTrue($published['data']['enabled']);

        // Privileged editor can still preview draft products.
        $GLOBALS['_fchub_payment_plans_test_post_statuses'][596] = 'draft';
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = true;
        $draftForEditor = $controller->show(new \WP_REST_Request(params: ['product_id' => 596, 'variation_id' => 433]));
        self::assertTrue($draftForEditor['data']['enabled']);
    }

    private function previewController(): ProductPagePreviewController
    {
        update_option(Constants::OPTION_SETTINGS, ['allow_full_payment_upfront' => true], false);
        $wpdb = new FakeWpdb();
        $wpdb->tables['wp_fct_product_details'] = [[
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
            'default_variation_id' => 433,
        ]];
        $wpdb->tables['wp_fct_product_variations'] = [
            ['id' => 433, 'post_id' => 596, 'item_price' => 180000, 'payment_type' => 'onetime', 'item_status' => 'active'],
            ['id' => 434, 'post_id' => 596, 'item_price' => 180000, 'payment_type' => 'subscription', 'item_status' => 'active'],
            ['id' => 435, 'post_id' => 596, 'item_price' => 40000, 'payment_type' => 'onetime', 'item_status' => 'active'],
        ];
        $repository = new ProductPlanConfigRepository($wpdb);
        $repository->save(596, [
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
        ]);

        return new ProductPagePreviewController(
            new ProductPagePreviewBuilder(
                $repository,
                new ProductPlanResolver($repository),
                new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
                new MerchantTextResolver(),
                new Clock(new DateTimeImmutable('2026-05-05 10:00:00', new DateTimeZone('UTC'))),
                new MoneyFormatter(),
                new PluginSettingsRepository(),
                new ProductPageSelection(),
            ),
            new ProductPagePanelRenderer(),
        );
    }
}
