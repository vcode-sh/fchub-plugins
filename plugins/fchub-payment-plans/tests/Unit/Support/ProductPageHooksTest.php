<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\FluentCart\ProductPageHooks;
use FChubPaymentPlans\FluentCart\ProductPagePanelRenderer;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\FluentCart\ProductPageSelection;
use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\MoneyFormatter;
use FChubPaymentPlans\Support\PurchaseMode;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Helpers\CartHelper;

final class ProductPageHooksTest extends PluginTestCase
{
    protected function tearDown(): void
    {
        unset(
            $_COOKIE['fchub_pp_product_1996'],
            $_COOKIE['fchub_pp_mode_1495'],
            $_REQUEST['fchub_payment_plan_mode'],
            $GLOBALS['_fchub_payment_plans_test_is_admin'],
        );
        parent::tearDown();
    }

    public function testPurchaseModeSelectionRespectsPrecedenceAndRejectsArbitraryValues(): void
    {
        $selection = new ProductPageSelection();

        // Injected/invalid values normalize to empty string.
        self::assertSame('', PurchaseMode::normalize('free_everything'));
        self::assertSame('', PurchaseMode::normalize(['array']));
        self::assertSame('full_payment', PurchaseMode::normalize('FULL_PAYMENT'));
        self::assertSame('payment_plan', PurchaseMode::normalize('payment_plan'));

        // Cart fallback when no request/cookie exists.
        CartHelper::$cart = (object) [
            'cart_data' => [[
                'object_id' => 1495,
                'other_info' => ['fchub_payment_plan_purchase_mode' => 'payment_plan'],
            ]],
        ];
        self::assertSame('payment_plan', $selection->currentMode(1495, 1996));

        // Product cookie overrides cart mode.
        $_COOKIE['fchub_pp_product_1996'] = 'full_payment';
        self::assertSame('full_payment', $selection->currentMode(1495, 1996));

        // Variation cookie overrides product cookie.
        $_COOKIE['fchub_pp_mode_1495'] = 'payment_plan';
        self::assertSame('payment_plan', $selection->currentMode(1495, 1996));

        // Request parameter overrides both cookies.
        $_REQUEST['fchub_payment_plan_mode'] = 'full_payment';
        self::assertSame('full_payment', $selection->currentMode(1495, 1996));

        // Invalid request parameter falls through to valid cookie.
        $_REQUEST['fchub_payment_plan_mode'] = '<script>hack</script>';
        self::assertSame('payment_plan', $selection->currentMode(1495, 1996));
    }

    public function testDecorateVariationPreservesOrmAndJsonOtherInfoAndIgnoresNonObjects(): void
    {
        $_COOKIE['fchub_pp_product_1996'] = 'full_payment';
        $hooks = $this->hooks();

        self::assertSame('not-an-object', $hooks->decorateVariationForPurchaseMode('not-an-object', ['item_id' => 1495]));

        $ormVariation = new class {
            /** @var array<string, mixed> */
            private array $attributes = [
                'id' => 1495,
                'post_id' => 1996,
                'other_info' => [
                    'payment_type' => 'onetime',
                    'tax_class' => 'standard',
                    'weight' => 1.5,
                ],
            ];

            public function getAttribute(string $key): mixed
            {
                return $this->attributes[$key] ?? null;
            }

            public function setAttribute(string $key, mixed $value): void
            {
                $this->attributes[$key] = $value;
            }
        };

        $decoratedOrm = $hooks->decorateVariationForPurchaseMode($ormVariation, ['item_id' => 1495]);
        $otherInfo = $decoratedOrm->getAttribute('other_info');
        self::assertSame('full_payment', $otherInfo['fchub_payment_plan_purchase_mode']);
        self::assertSame('onetime', $otherInfo['payment_type']);
        self::assertSame('standard', $otherInfo['tax_class']);
        self::assertSame(1.5, $otherInfo['weight']);

        // stdClass with JSON-encoded other_info must decode and preserve existing fields.
        $jsonVariation = (object) [
            'id' => 1495,
            'post_id' => 1996,
            'other_info' => '{"payment_type":"onetime","custom_key":"keep"}',
        ];
        $decoratedJson = $hooks->decorateVariationForPurchaseMode($jsonVariation, ['item_id' => 1495]);
        self::assertSame('full_payment', $decoratedJson->other_info['fchub_payment_plan_purchase_mode']);
        self::assertSame('keep', $decoratedJson->other_info['custom_key']);
    }

    public function testRenderBeforeActionsBlockOutputsVariationMapSkipsAdminAndBlockFilterDeduplicates(): void
    {
        $hooks = $this->hooks();

        // Admin requests must not emit storefront markup.
        $GLOBALS['_fchub_payment_plans_test_is_admin'] = true;
        ob_start();
        $hooks->renderBeforeActionsBlock([
            'product' => (object) ['ID' => 1996],
            'variant' => (object) ['id' => 1493],
        ]);
        self::assertSame('', (string) ob_get_clean());

        // Storefront renders variation map for both active variations.
        $GLOBALS['_fchub_payment_plans_test_is_admin'] = false;
        ob_start();
        $hooks->renderBeforeActionsBlock([
            'product' => (object) ['ID' => 1996],
            'variant' => (object) ['id' => 1493],
        ]);
        $panel = (string) ob_get_clean();

        self::assertStringContainsString('data-fchub-payment-plan-product-card', $panel);
        self::assertStringContainsString('data-fchub-plan-variations', $panel);
        self::assertStringContainsString('"1493"', $panel);
        self::assertStringContainsString('"1494"', $panel);

        // Block fallback must not duplicate an already-rendered card.
        $alreadyRendered = '<div data-product-id="1996" class="fct_buy_section"><div class="fct-product-buttons-wrap">'
            . $panel
            . '<button data-fluent-cart-add-to-cart-button data-cart-id="1493">Add</button></div></div>';
        self::assertSame(1, substr_count($hooks->appendPanelToBuySection($alreadyRendered, []), 'data-fchub-payment-plan-product-card'));

        // Block fallback injects the card once when the native action did not run.
        $bareBlock = '<div data-product-id="1996" class="fct_buy_section"><div class="fct-product-buttons-wrap">'
            . '<button data-fluent-cart-add-to-cart-button data-cart-id="1493">Add</button></div></div>';
        self::assertSame(1, substr_count($hooks->appendPanelToBuySection($bareBlock, []), 'data-fchub-payment-plan-product-card'));
    }

    public function testPanelRendererSkipsDisabledPreviewAndEscapesUntrustedFields(): void
    {
        $renderer = new ProductPagePanelRenderer();

        self::assertSame('', $renderer->render(['enabled' => false], 'https://example.com/wp-json/preview'));

        $html = $renderer->render([
            'enabled' => true,
            'product_id' => 10,
            'variation_id' => 20,
            'plan_label' => 'Deposit <script>alert(1)</script>',
            'price_label' => '€1,000.00',
            'deposit_label' => '€200.00',
            'balance_label' => '€800.00',
            'due_date_label' => 'Aug 1, 2026',
            'collection_mode' => 'require_auto',
            'checkout_disclosure' => '<img src=x onerror=alert(1)>Charged on due date.',
            'allow_full_payment_upfront' => true,
            'forced_full_payment' => false,
            'selected_mode' => 'payment_plan',
        ], 'https://example.com/wp-json/preview');

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<img ', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertStringContainsString('€200.00', $html);
        self::assertStringContainsString('€800.00', $html);
    }

    private function hooks(): ProductPageHooks
    {
        $wpdb = new FakeWpdb();
        $wpdb->tables['wp_fct_product_details'] = [[
            'post_id' => 1996,
            'min_price' => 100000,
            'max_price' => 120000,
            'variation_type' => 'simple_variations',
            'default_variation_id' => 1493,
        ]];
        $wpdb->tables['wp_fct_product_variations'] = [
            ['id' => 1493, 'post_id' => 1996, 'item_price' => 100000, 'payment_type' => 'onetime', 'item_status' => 'active'],
            ['id' => 1494, 'post_id' => 1996, 'item_price' => 120000, 'payment_type' => 'onetime', 'item_status' => 'active'],
        ];
        $repository = new ProductPlanConfigRepository($wpdb);
        $repository->save(1996, [
            'enabled' => true,
            'label' => 'Deposit + balance',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2027-05-10',
            'timezone' => 'Europe/Warsaw',
            'late_purchase_policy' => 'pay_full_now',
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'remaining',
            'collection_mode' => 'manual_only',
            'native_bill_times' => 1,
        ]);

        $selection = new ProductPageSelection();
        $previewBuilder = new ProductPagePreviewBuilder(
            $repository,
            new ProductPlanResolver($repository),
            new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
            new MerchantTextResolver(),
            new Clock(new DateTimeImmutable('2026-12-15 10:00:00', new DateTimeZone('UTC'))),
            new MoneyFormatter(),
            new PluginSettingsRepository(),
            $selection,
        );

        return new ProductPageHooks($previewBuilder, new ProductPagePanelRenderer(), $selection);
    }
}
