<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Http;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\FluentCart\ProductPageSelection;
use FChubPaymentPlans\Http\Controllers\ShopCardChoiceController;
use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class ShopCardChoiceHttpTest extends PluginTestCase
{
    public function testRequiresChoiceOnlyWhenUpfrontEnabledAndVariationEligible(): void
    {
        update_option(Constants::OPTION_SETTINGS, ['allow_full_payment_upfront' => true], false);
        $controller = new ShopCardChoiceController($this->previewBuilder());

        // Eligible variation with upfront choice enabled -> requires_choice = true.
        $eligible = $controller->show(new \WP_REST_Request(params: ['variation_id' => 433]));
        self::assertTrue($eligible['data']['requires_choice']);
        self::assertSame(596, $eligible['data']['product_id']);
        self::assertSame(433, $eligible['data']['variation_id']);

        // Unknown variation -> requires_choice = false.
        $unknown = $controller->show(new \WP_REST_Request(params: ['variation_id' => 9999]));
        self::assertFalse($unknown['data']['requires_choice']);

        // Global upfront choice disabled -> requires_choice = false even for eligible variation.
        update_option(Constants::OPTION_SETTINGS, ['allow_full_payment_upfront' => false], false);
        $disabled = $controller->show(new \WP_REST_Request(params: ['variation_id' => 433]));
        self::assertFalse($disabled['data']['requires_choice']);
        self::assertSame(596, $disabled['data']['product_id']);
    }

    public function testShopCardChoiceHidesUnpublishedProductsFromNonPrivilegedCallers(): void
    {
        update_option(Constants::OPTION_SETTINGS, ['allow_full_payment_upfront' => true], false);
        $controller = new ShopCardChoiceController($this->previewBuilder());
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;

        foreach (['draft', 'private', false] as $status) {
            $GLOBALS['_fchub_payment_plans_test_post_statuses'][596] = $status;
            $hidden = $controller->show(new \WP_REST_Request(params: ['variation_id' => 433]));
            self::assertFalse($hidden['data']['requires_choice']);
            self::assertNull($hidden['data']['product_id']);
            self::assertSame(433, $hidden['data']['variation_id']);
        }

        // Published product remains accessible to public callers.
        $GLOBALS['_fchub_payment_plans_test_post_statuses'][596] = 'publish';
        $published = $controller->show(new \WP_REST_Request(params: ['variation_id' => 433]));
        self::assertTrue($published['data']['requires_choice']);
        self::assertSame(596, $published['data']['product_id']);

        // Privileged editor can still inspect draft products.
        $GLOBALS['_fchub_payment_plans_test_post_statuses'][596] = 'draft';
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = true;
        $draftForEditor = $controller->show(new \WP_REST_Request(params: ['variation_id' => 433]));
        self::assertTrue($draftForEditor['data']['requires_choice']);
        self::assertSame(596, $draftForEditor['data']['product_id']);
    }

    private function previewBuilder(): ProductPagePreviewBuilder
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

        return new ProductPagePreviewBuilder(
            $repository,
            new ProductPlanResolver($repository),
            new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
            new MerchantTextResolver(),
            new Clock(new DateTimeImmutable('2026-05-05 10:00:00', new DateTimeZone('UTC'))),
            new MoneyFormatter(),
            new PluginSettingsRepository(),
            new ProductPageSelection(),
        );
    }
}
