<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\AutomaticCollection;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapability;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityMatrix;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityResolver;
use FChubPaymentPlans\Domain\Checkout\CartPlanDetector;
use FChubPaymentPlans\Domain\Checkout\CartProjection;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\CheckoutProjectionHooks;
use FChubPaymentPlans\FluentCart\CheckoutRuntimeContext;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Helpers\CartHelper;
use FluentCart\App\Models\Product;
use FluentCart\App\Modules\PaymentMethods\Core\GatewayManager;

final class GatewayCapabilityMatrixTest extends PluginTestCase
{
    public function testSubscriptionCapableGatewayProjectsNativeSubscription(): void
    {
        $this->seedPlanConfig(['collection_mode' => 'prefer_auto']);
        $gateway = new MatrixGateway(['subscriptions' => true]);
        GatewayManager::seed('stripe', $gateway);

        $fillData = $this->hooks()->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'stripe'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertTrue($this->resolver()->supports('stripe', GatewayCapability::Subscriptions));
        self::assertSame(['subscriptions', 'subscriptions'], $gateway->featureChecks());
        self::assertSame('native_subscription', $fillData['checkout_data']['fchub_payment_plan']['projection_mode']);
        self::assertSame('subscription', $fillData['cart_data'][0]['payment_type']);
        self::assertSame(25000, $fillData['cart_data'][0]['unit_price']);
        self::assertSame(20000, $fillData['cart_data'][0]['other_info']['signup_fee']);
    }

    public function testUnsupportedGatewayFallsBackInPreferAutoAndBlocksInRequireAuto(): void
    {
        GatewayManager::seed('offline_payment', new MatrixGateway(['refunds' => true]));

        $this->seedPlanConfig(['collection_mode' => 'prefer_auto']);
        $fillData = $this->hooks()->patchCheckoutData([
            'checkout_data' => [],
            'cart_data' => [$this->cartItem()],
            'hook_changes' => ['shipping' => false, 'tax' => false],
        ], [
            'changes' => ['_fct_pay_method' => 'offline_payment'],
            'cart' => (object) ['currency' => 'EUR'],
        ]);

        self::assertSame('manual_payment_link', $fillData['checkout_data']['fchub_payment_plan']['projection_mode']);
        self::assertSame('onetime', $fillData['cart_data'][0]['payment_type']);
        self::assertSame(20000, $fillData['cart_data'][0]['unit_price']);

        $this->seedPlanConfig(['collection_mode' => 'require_auto']);
        CartHelper::$cart = (object) [
            'cart_data' => [$this->cartItem()],
            'checkout_data' => ['payment_method' => 'offline_payment'],
            'currency' => 'EUR',
        ];

        $result = $this->hooks()->validateCheckout(true, ['payment_method' => 'offline_payment']);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('fchub_payment_plan_checkout_blocked', $result->get_error_code());
        self::assertSame('automatic_collection_unsupported_gateway', $result->get_error_data()['reason'] ?? null);
    }

    public function testResolverDependsOnlyOnFluentCartSubscriptionsCapabilityAndHandlesUnknownOrEmptySlugs(): void
    {
        $redsysWithoutSubscriptions = new RedsysLikeGateway(['redsys_recurring_adapter' => true]);
        $redsysWithSubscriptions = new RedsysLikeGateway(['subscriptions' => true]);
        GatewayManager::seed('redsys_private_adapter_only', $redsysWithoutSubscriptions);
        GatewayManager::seed('redsys_fluentcart_subscription', $redsysWithSubscriptions);

        $resolver = $this->resolver();
        self::assertFalse($resolver->supports('redsys_private_adapter_only', GatewayCapability::Subscriptions));
        self::assertTrue($resolver->supports('redsys_fluentcart_subscription', GatewayCapability::Subscriptions));
        self::assertFalse($resolver->supports('unregistered_gateway', GatewayCapability::Subscriptions));
        self::assertFalse($resolver->supports('', GatewayCapability::Subscriptions));
        self::assertSame(['subscriptions'], $redsysWithoutSubscriptions->featureChecks());
        self::assertSame(['subscriptions'], $redsysWithSubscriptions->featureChecks());
    }

    public function testGatewayMatrixReportsEnabledStatusBehavioursAcrossModesAndLastProof(): void
    {
        $wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $wpdb;
        $schedules = new ScheduleRepository($wpdb);
        GatewayManager::seed('stripe', new MatrixGateway(['subscriptions' => true], title: 'Stripe'));
        GatewayManager::seed('offline_payment', new MatrixGateway([], title: 'Offline payment'));
        GatewayManager::seed('disabled_gateway', new MatrixGateway(['subscriptions' => true], enabled: false));
        $schedules->insert([
            'uuid' => 'schedule-stripe-proof',
            'status' => ScheduleStatus::Paid->value,
            'customer_id' => 301,
            'deposit_order_id' => 991,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'payment_method' => 'stripe',
            'collection_mode' => 'prefer_auto',
            'collection_engine' => 'fluentcart_subscription',
            'updated_at_gmt' => '2026-09-15 08:00:00',
        ]);

        $matrix = new GatewayCapabilityMatrix($this->resolver(), $schedules);

        $requireAutoRows = $matrix->rows('require_auto');
        self::assertSame(['disabled_gateway', 'offline_payment', 'stripe'], array_column($requireAutoRows, 'slug'));
        self::assertSame('disabled', $requireAutoRows[0]['selected_collection_behaviour']);
        self::assertSame('blocked', $requireAutoRows[1]['selected_collection_behaviour']);
        self::assertFalse($requireAutoRows[1]['subscriptions_support']);
        self::assertSame('fluentcart_subscription', $requireAutoRows[2]['selected_collection_behaviour']);
        self::assertSame('automatic_paid', $requireAutoRows[2]['last_proof_result']['result']);
        self::assertSame('schedule-stripe-proof', $requireAutoRows[2]['last_proof_result']['schedule_uuid']);

        // In manual_only mode, even subscription-capable enabled gateways use manual payment links.
        $manualRows = $matrix->rows('manual_only');
        self::assertSame('disabled', $manualRows[0]['selected_collection_behaviour']);
        self::assertSame('native_payment_link', $manualRows[1]['selected_collection_behaviour']);
        self::assertSame('native_payment_link', $manualRows[2]['selected_collection_behaviour']);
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
     * @return array<string, mixed>
     */
    private function cartItem(): array
    {
        return [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'payment_type' => 'onetime',
            'unit_price' => 45000,
            'subtotal' => 45000,
            'other_info' => ['payment_type' => 'onetime'],
        ];
    }

    private function hooks(): CheckoutProjectionHooks
    {
        return new CheckoutProjectionHooks(
            new CartPlanDetector(new ProductPlanResolver(new ProductPlanConfigRepository())),
            new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()),
            $this->resolver(),
            new CartProjection(),
            new Clock(new DateTimeImmutable('2026-04-24 10:00:00', new DateTimeZone('UTC'))),
            new CheckoutRuntimeContext(),
        );
    }

    private function resolver(): GatewayCapabilityResolver
    {
        return new GatewayCapabilityResolver();
    }
}
