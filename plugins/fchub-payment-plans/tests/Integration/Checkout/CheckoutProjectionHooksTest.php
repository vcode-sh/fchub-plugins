<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityResolver;
use FChubPaymentPlans\Domain\Checkout\CartPlanDetector;
use FChubPaymentPlans\Domain\Checkout\CartProjection;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\FluentCart\CheckoutProjectionHooks;
use FChubPaymentPlans\FluentCart\CheckoutRuntimeContext;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Product;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;

final class CheckoutProjectionHooksTest extends PluginTestCase
{
    public function testPatchStoresCheckoutSnapshotAndProjectsNativeSubscriptionWithPriceLock(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'prefer_auto']);
        GatewayManager::seed('stripe', $this->gateway(true));

        $fillData = $this->hooks()->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'all_data' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertSame('native_subscription', $fillData['checkout_data']['fchub_payment_plan']['projection_mode']);
        self::assertSame(20000, $fillData['checkout_data']['fchub_payment_plan']['deposit_amount']);
        self::assertSame('subscription', $fillData['cart_data'][0]['payment_type']);
        self::assertSame(25000, $fillData['cart_data'][0]['unit_price']);
        self::assertSame(20000, $fillData['cart_data'][0]['other_info']['signup_fee']);
        self::assertSame('yes', $fillData['cart_data'][0]['other_info']['is_price_locked']);
        self::assertTrue($fillData['hook_changes']['tax']);
        self::assertTrue($fillData['hook_changes']['shipping']);
    }

    public function testSwitchingPreviouslyProjectedDepositOrSubscriptionBackToFullPaymentRestoresFullPriceWithoutZeroExploit(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'prefer_auto']);
        GatewayManager::seed('stripe', $this->gateway(true));
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        // 1. Project as native subscription (unit_price=25000, signup_fee=20000, is_price_locked='yes').
        $projectedSub = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);
        self::assertSame(25000, $projectedSub['cart_data'][0]['unit_price']);
        self::assertSame('subscription', $projectedSub['cart_data'][0]['payment_type']);

        // Buyer switches back to full_payment -> MUST restore full 45000 price and strip subscription/lock keys.
        $switchedSub = $projectedSub['cart_data'];
        $switchedSub[0]['other_info']['fchub_payment_plan_purchase_mode'] = 'full_payment';

        $restoredFromSub = $hooks->patchCheckoutData([
            'checkout_data' => $projectedSub['checkout_data'],
            'cart_data' => $switchedSub,
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertArrayNotHasKey('fchub_payment_plan', $restoredFromSub['checkout_data']);
        self::assertSame('onetime', $restoredFromSub['cart_data'][0]['payment_type']);
        self::assertSame(45000, $restoredFromSub['cart_data'][0]['unit_price']);
        self::assertSame(45000, $restoredFromSub['cart_data'][0]['subtotal']);
        self::assertSame(45000, $restoredFromSub['cart_data'][0]['line_total']);
        foreach (['is_price_locked', 'signup_fee', 'trial_days', 'repeat_interval', 'times', 'fchub_payment_plan_projected', 'fchub_payment_plan'] as $staleKey) {
            self::assertArrayNotHasKey($staleKey, $restoredFromSub['cart_data'][0]['other_info']);
        }

        // 2. Project as manual deposit (unit_price=20000), then switch to full_payment -> MUST restore 45000.
        $projectedManual = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);
        self::assertSame(20000, $projectedManual['cart_data'][0]['unit_price']);

        $switchedManual = $projectedManual['cart_data'];
        $switchedManual[0]['other_info']['fchub_payment_plan_purchase_mode'] = 'full_payment';

        $restoredFromManual = $hooks->patchCheckoutData([
            'checkout_data' => $projectedManual['checkout_data'],
            'cart_data' => $switchedManual,
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertArrayNotHasKey('fchub_payment_plan', $restoredFromManual['checkout_data']);
        self::assertSame(45000, $restoredFromManual['cart_data'][0]['unit_price']);
        self::assertSame(45000, $restoredFromManual['cart_data'][0]['line_total']);
        self::assertArrayNotHasKey('is_price_locked', $restoredFromManual['cart_data'][0]['other_info']);
        self::assertArrayNotHasKey('fchub_payment_plan_projected', $restoredFromManual['cart_data'][0]['other_info']);
    }

    public function testSyncCartItemsProjectsOnAddAndSkipsBalanceSettlementCustomCheckout(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'manual_only']);
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $cart = $this->fakeCart([$this->cartItem()]);
        $hooks->syncCartItems(['cart' => $cart]);

        self::assertSame(1, $cart->saves);
        self::assertSame(20000, $cart->cart_data[0]['unit_price']);
        self::assertSame('yes', $cart->cart_data[0]['other_info']['is_price_locked']);
        self::assertSame(25000, $cart->checkout_data['fchub_payment_plan']['balance_amount']);

        // Balance settlement custom checkout must never be re-projected or blocked.
        $balanceItem = $this->cartItem([
            'unit_price' => 25000,
            'subtotal' => 25000,
            'other_info' => [
                'fchub_payment_plan_balance' => [
                    Constants::BALANCE_ORDER_SETTLEMENT_KEY => 'yes',
                ],
            ],
        ]);
        $balanceCart = $this->fakeCart([$balanceItem], ['custom_checkout' => 'yes']);
        $hooks->syncCartItems(['cart' => $balanceCart]);

        self::assertSame(0, $balanceCart->saves);
        self::assertSame(25000, $balanceCart->cart_data[0]['unit_price']);

        CartHelper::$cart = $balanceCart;
        self::assertTrue($hooks->validateCheckout(true, ['payment_method' => 'offline_payment']));
    }

    public function testRepeatedProjectionAndMissingCheckoutSnapshotRecoverOriginalTotalWithoutCompoundingDeposit(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'manual_only']);
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $firstPass = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        // Second pass with checkout_data intact must not re-apply deposit on top of deposit.
        $secondPass = $hooks->patchCheckoutData([
            'checkout_data' => $firstPass['checkout_data'],
            'cart_data' => $firstPass['cart_data'],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);
        self::assertSame(45000, $secondPass['checkout_data']['fchub_payment_plan']['product_total']);
        self::assertSame(20000, $secondPass['cart_data'][0]['unit_price']);

        // Recovery from cart item other_info when checkout_data was wiped.
        $recoveredPass = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => $firstPass['cart_data'],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);
        self::assertSame(45000, $recoveredPass['checkout_data']['fchub_payment_plan']['product_total']);
        self::assertSame(20000, $recoveredPass['checkout_data']['fchub_payment_plan']['deposit_amount']);
        self::assertSame(25000, $recoveredPass['checkout_data']['fchub_payment_plan']['balance_amount']);
    }

    public function testSwitchingFromNativeSubscriptionToManualClearsSubscriptionKeysAndPreservesPriceLock(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'prefer_auto']);
        GatewayManager::seed('stripe', $this->gateway(true));
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $native = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        $manual = $hooks->patchCheckoutData([
            'checkout_data' => $native['checkout_data'],
            'cart_data' => $native['cart_data'],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertSame('manual_payment_link', $manual['checkout_data']['fchub_payment_plan']['projection_mode']);
        self::assertSame('onetime', $manual['cart_data'][0]['payment_type']);
        self::assertSame(20000, $manual['cart_data'][0]['unit_price']);
        self::assertSame('yes', $manual['cart_data'][0]['other_info']['is_price_locked']);
        foreach (['trial_days', 'repeat_interval', 'times', 'manage_setup_fee', 'signup_fee_name', 'signup_fee', 'billing_summary'] as $key) {
            self::assertArrayNotHasKey($key, $manual['cart_data'][0]['other_info']);
        }
    }

    public function testBlockedQuoteClearsStaleProjectionAndRestoresFullItemPrice(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'require_auto']);
        GatewayManager::seed('stripe', $this->gateway(true));
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $projected = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        $blocked = $hooks->patchCheckoutData([
            'checkout_data' => $projected['checkout_data'],
            'cart_data' => $projected['cart_data'],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertArrayNotHasKey('fchub_payment_plan', $blocked['checkout_data']);
        self::assertSame('onetime', $blocked['cart_data'][0]['payment_type']);
        self::assertSame(45000, $blocked['cart_data'][0]['unit_price']);
        self::assertArrayNotHasKey('trial_days', $blocked['cart_data'][0]['other_info']);
        self::assertArrayNotHasKey('is_price_locked', $blocked['cart_data'][0]['other_info']);
        self::assertArrayNotHasKey('fchub_payment_plan_projected', $blocked['cart_data'][0]['other_info']);
    }

    public function testQuantityMutationScalesOriginalPriceAndMultiQtyNativeSubscriptionPreservesDivisibleAmounts(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'prefer_auto']);
        GatewayManager::seed('stripe', $this->gateway(true));
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $manualFirst = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        $updatedCart = $manualFirst['cart_data'];
        $updatedCart[0]['quantity'] = 3;

        $manualScaled = $hooks->patchCheckoutData([
            'checkout_data' => $manualFirst['checkout_data'],
            'cart_data' => $updatedCart,
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertSame(3, $manualScaled['checkout_data']['fchub_payment_plan']['original_quantity']);
        self::assertSame(135000, $manualScaled['checkout_data']['fchub_payment_plan']['product_total']);
        self::assertSame(60000, $manualScaled['checkout_data']['fchub_payment_plan']['deposit_amount']);
        self::assertSame(75000, $manualScaled['checkout_data']['fchub_payment_plan']['balance_amount']);
        self::assertSame(3, $manualScaled['cart_data'][0]['quantity']);
        self::assertSame(20000, $manualScaled['cart_data'][0]['unit_price']);

        $autoTwo = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem(['quantity' => 2, 'unit_price' => 45000, 'subtotal' => 90000])],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertSame(2, $autoTwo['cart_data'][0]['quantity']);
        self::assertSame(25000, $autoTwo['cart_data'][0]['unit_price']);
        self::assertSame(50000, $autoTwo['cart_data'][0]['subtotal']);
        self::assertSame(20000, $autoTwo['cart_data'][0]['other_info']['signup_fee']);
    }

    public function testValidationEnforcesConsentTamperProtectionCouponBlocksAndMixedCartGuards(): void
    {
        $this->seedPlanConfig([
            'collection_mode' => 'prefer_auto',
            'block_coupons' => true,
            'block_order_bumps' => true,
        ]);
        GatewayManager::seed('stripe', $this->gateway(true));
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $projected = $hooks->patchCheckoutData([
            'checkout_data' => [
                'tax_data' => ['tax_total' => 2300],
                'shipping_data' => ['shipping_charge' => 1500],
                'fees' => [['amount' => 400]],
            ],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);
        self::assertSame(2300, $projected['checkout_data']['fchub_payment_plan']['tax_amount']);
        self::assertSame(1500, $projected['checkout_data']['fchub_payment_plan']['shipping_amount']);
        self::assertSame(400, $projected['checkout_data']['fchub_payment_plan']['fee_amount']);

        // 1. Missing consent blocks native subscription checkout.
        CartHelper::$cart = (object) [
            'cart_data' => $projected['cart_data'],
            'checkout_data' => $projected['checkout_data'],
            'currency' => 'EUR',
        ];
        $noConsent = $hooks->validateCheckout(true, ['payment_method' => 'stripe']);
        self::assertInstanceOf(\WP_Error::class, $noConsent);
        self::assertSame('fchub_payment_plan_consent_required', $noConsent->get_error_code());

        // 2. Confirmed consent passes validation on projected subscription cart.
        self::assertTrue($hooks->validateCheckout(true, [
            'payment_method' => 'stripe',
            'fchub_payment_plan_consent' => '1',
        ]));

        // 3. Lowered posted quote amounts rejected as tampered.
        $tampered = $hooks->validateCheckout(true, [
            'payment_method' => 'stripe',
            'fchub_payment_plan_consent' => '1',
            'fchub_payment_plan' => ['deposit_amount' => 100, 'balance_amount' => 100],
        ]);
        self::assertInstanceOf(\WP_Error::class, $tampered);
        self::assertSame('fchub_payment_plan_quote_tampered', $tampered->get_error_code());

        // 4. Coupon blocked both via filterCanUseCoupon and validateCheckout (coupons array + coupon_discount).
        $canUse = $hooks->filterCanUseCoupon(true, [
            'cart' => CartHelper::$cart,
            'cart_items' => $projected['cart_data'],
        ]);
        self::assertInstanceOf(\WP_Error::class, $canUse);
        self::assertSame('fchub_payment_plan_coupon_blocked', $canUse->get_error_code());

        CartHelper::$cart->coupons = ['SAVE10'];
        $couponValidation = $hooks->validateCheckout(true, [
            'payment_method' => 'stripe',
            'fchub_payment_plan_consent' => '1',
        ]);
        self::assertInstanceOf(\WP_Error::class, $couponValidation);
        self::assertSame('fchub_payment_plan_coupon_blocked', $couponValidation->get_error_code());

        // 5. Mixed cart with another regular item is blocked.
        CartHelper::$cart = (object) [
            'cart_data' => [
                $this->cartItem(),
                [
                    'post_id' => 999,
                    'object_id' => 998,
                    'quantity' => 1,
                    'payment_type' => 'onetime',
                    'unit_price' => 5000,
                    'subtotal' => 5000,
                    'other_info' => ['payment_type' => 'onetime'],
                ],
            ],
            'checkout_data' => [],
            'currency' => 'EUR',
        ];
        $mixed = $hooks->validateCheckout(true, [
            'payment_method' => 'stripe',
            'fchub_payment_plan_consent' => '1',
        ]);
        self::assertInstanceOf(\WP_Error::class, $mixed);
        self::assertSame('fchub_payment_plan_checkout_blocked', $mixed->get_error_code());
        self::assertSame('mixed_cart_not_allowed', $mixed->get_error_data()['reason']);
    }

    public function testCheapVariationPricedAtOrBelowFixedDepositFallsBackToFullPaymentWithoutDeadlock(): void
    {
        $this->seedPlanConfig([
            'collection_mode' => 'manual_only',
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
        ]);
        GatewayManager::seed('offline_payment', $this->gateway(false));
        $hooks = $this->hooks();

        $cheapVariation = $this->cartItem([
            'object_id' => 201,
            'unit_price' => 15000,
            'subtotal' => 15000,
        ]);

        $patched = $hooks->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$cheapVariation],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);
        self::assertArrayNotHasKey('fchub_payment_plan', $patched['checkout_data']);
        self::assertSame(15000, $patched['cart_data'][0]['unit_price']);

        CartHelper::$cart = (object) [
            'cart_data' => [$cheapVariation],
            'checkout_data' => [],
            'currency' => 'EUR',
        ];
        self::assertTrue($hooks->validateCheckout(true, ['payment_method' => 'offline_payment']));
    }

    public function testCheckoutSummaryAndDisclosureFragmentsEscapeTextPreserveConsentStateAndRegisterBeforeTaxShipping(): void
    {
        $hooks = $this->hooks();
        $hooks->register();

        $patchFilters = $GLOBALS['_fchub_payment_plans_test_filters']['fluent_cart/checkout/before_patch_checkout_data'] ?? [];
        self::assertSame(5, $patchFilters[0]['priority'] ?? null);
        self::assertSame('stripe', (new CheckoutRuntimeContext())->paymentMethod(['form_data' => ['_fct_pay_method' => 'stripe']], []));

        $snapshot = [
            'projection_mode' => 'native_subscription',
            'plan_label' => 'VIP Deposit',
            'currency' => 'EUR',
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'disclosure' => ['text' => 'Deposit <script>bad()</script> today.'],
            'consent' => ['text' => 'I agree to <b>auto</b> charge.'],
        ];

        ob_start();
        $hooks->renderCheckoutSummary(['cart' => (object) ['checkout_data' => ['fchub_payment_plan' => $snapshot]]]);
        $summaryHtml = (string) ob_get_clean();

        self::assertStringContainsString('250.00 EUR', $summaryHtml);
        self::assertStringContainsString('Due Sep 15, 2026', $summaryHtml);
        self::assertStringNotContainsString('<script>', $summaryHtml);
        self::assertStringNotContainsString('<b>auto</b>', $summaryHtml);
        self::assertStringContainsString('name="fchub_payment_plan_consent"', $summaryHtml);

        $fragment = $hooks->appendDisclosureFragment([], [
            'all_data' => ['fchub_payment_plan_consent' => '1'],
            'cart' => (object) ['checkout_data' => ['fchub_payment_plan' => $snapshot]],
        ]);
        self::assertSame('[data-fchub-payment-plan-disclosure]', $fragment[0]['selector']);
        self::assertStringContainsString('checked', $fragment[0]['content']);

        // Full payment renders without an upcoming balance or consent checkbox.
        ob_start();
        $hooks->renderCheckoutSummary([
            'cart' => (object) [
                'checkout_data' => [
                    'fchub_payment_plan' => [
                        'projection_mode' => 'full_payment',
                        'currency' => 'EUR',
                        'deposit_amount' => 45000,
                        'balance_amount' => 0,
                    ],
                ],
            ],
        ]);
        $fullHtml = (string) ob_get_clean();
        self::assertStringContainsString('No upcoming payment', $fullHtml);
        self::assertStringNotContainsString('fchub_payment_plan_consent', $fullHtml);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function seedPlanConfig(array $overrides = []): void
    {
        Product::seed(100);
        (new ProductPlanConfigRepository())->save(100, PlanConfig::fromArray(array_replace_recursive([
            'enabled' => true,
            'plan_kind' => 'event',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-09-15',
            'due_time' => '09:30',
            'timezone' => 'Europe/Warsaw',
            'late_purchase_policy' => 'pay_full_now',
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'remaining',
            'collection_mode' => 'prefer_auto',
            'native_bill_times' => 1,
            'texts' => [
                'default_locale' => 'en_US',
                'label' => ['en_US' => 'Deposit + balance'],
                'checkout_disclosure' => ['en_US' => 'Pay the deposit today and the balance on the due date.'],
                'consent_text' => ['en_US' => 'I authorise the scheduled balance collection.'],
            ],
        ], $overrides))->toArray());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function cartItem(array $overrides = []): array
    {
        return array_replace_recursive([
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'payment_type' => 'onetime',
            'unit_price' => 45000,
            'subtotal' => 45000,
            'other_info' => ['payment_type' => 'onetime'],
        ], $overrides);
    }

    /**
     * @param list<array<string, mixed>> $cartData
     * @param array<string, mixed> $checkoutData
     */
    private function fakeCart(array $cartData, array $checkoutData = []): object
    {
        return new class ($cartData, $checkoutData) {
            public string $currency = 'EUR';
            public int $saves = 0;

            /**
             * @param list<array<string, mixed>> $cart_data
             * @param array<string, mixed> $checkout_data
             */
            public function __construct(public array $cart_data, public array $checkout_data)
            {
            }

            public function save(): void
            {
                $this->saves++;
            }
        };
    }

    private function hooks(): CheckoutProjectionHooks
    {
        return new CheckoutProjectionHooks(
            new CartPlanDetector(new ProductPlanResolver(new ProductPlanConfigRepository())),
            new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
            new GatewayCapabilityResolver(),
            new CartProjection(),
            new Clock(new DateTimeImmutable('2026-04-24 10:00:00', new DateTimeZone('UTC'))),
            new CheckoutRuntimeContext(),
        );
    }

    private function gateway(bool $supportsSubscriptions): object
    {
        return new class ($supportsSubscriptions) {
            public function __construct(private readonly bool $supportsSubscriptions)
            {
            }

            public function has(string $feature): bool
            {
                return $feature === 'subscriptions' && $this->supportsSubscriptions;
            }
        };
    }
}
