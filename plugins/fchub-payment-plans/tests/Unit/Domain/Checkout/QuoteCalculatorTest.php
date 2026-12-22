<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Domain\Checkout;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Checkout\CartItemContext;
use FChubPaymentPlans\Domain\Checkout\CartPlanDetector;
use FChubPaymentPlans\Domain\Checkout\CartPlanItem;
use FChubPaymentPlans\Domain\Checkout\CartProjection;
use FChubPaymentPlans\Domain\Checkout\CheckoutProjectionMode;
use FChubPaymentPlans\Domain\Checkout\CheckoutQuote;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Unit\Domain\DomainTestCase;

final class QuoteCalculatorTest extends DomainTestCase
{
    public function testPercentDepositFloorsMinorUnitsAndPreservesExactTotalInvariant(): void
    {
        // 33% of 10001 minor units = 3300.33 -> floor = 3300 deposit, 6701 balance; sum == 10001.
        $quote = $this->quote([
            'deposit_type' => 'percent',
            'deposit_percent' => 33,
            'balance_type' => 'remaining',
        ], item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 10001,
            'payment_type' => 'onetime',
        ]);

        self::assertFalse($quote->blocked());
        self::assertSame(10001, $quote->productTotalMinor());
        self::assertSame(3300, $quote->depositAmountMinor());
        self::assertSame(6701, $quote->balanceAmountMinor());
        self::assertSame($quote->productTotalMinor(), $quote->depositAmountMinor() + $quote->balanceAmountMinor());

        // IEEE-754 edge case: 29% of 100 minor units MUST be exact 29 (not 28 via float floor(28.999999999999996)).
        $exact = $this->quote([
            'deposit_type' => 'percent',
            'deposit_percent' => 29,
            'balance_type' => 'remaining',
        ], item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 100,
            'payment_type' => 'onetime',
        ]);
        self::assertSame(29, $exact->depositAmountMinor());
        self::assertSame(71, $exact->balanceAmountMinor());
    }

    public function testPreferAutoAndRequireAutoRespectGatewayCapabilityAndMax365DayTrialWindow(): void
    {
        // Exactly 365 days ahead -> NativeSubscription allowed.
        $at365 = $this->quote([
            'collection_mode' => 'require_auto',
            'due_rule_type' => 'days_after_purchase',
            'relative_days' => 365,
        ], purchaseAt: '2026-04-24 10:00:00', gatewaySupportsSubscriptions: true);
        self::assertSame(CheckoutProjectionMode::NativeSubscription, $at365->projectionMode());
        self::assertSame(365, $at365->trialDays());

        // > 365 days ahead -> prefer_auto falls back to manual; require_auto blocks with explicit error.
        $preferTooFar = $this->quote([
            'collection_mode' => 'prefer_auto',
            'due_date' => '2027-06-01',
        ], purchaseAt: '2026-04-24 10:00:00', gatewaySupportsSubscriptions: true);
        self::assertSame(CheckoutProjectionMode::ManualPaymentLink, $preferTooFar->projectionMode());
        self::assertFalse($preferTooFar->blocked());

        $requireTooFar = $this->quote([
            'collection_mode' => 'require_auto',
            'due_date' => '2027-06-01',
        ], purchaseAt: '2026-04-24 10:00:00', gatewaySupportsSubscriptions: true);
        self::assertTrue($requireTooFar->blocked());
        self::assertSame(CheckoutProjectionMode::Blocked, $requireTooFar->projectionMode());
        self::assertContains('automatic_collection_due_date_out_of_range', $requireTooFar->errors());

        // Unsupported gateway in require_auto blocks with explicit error.
        $unsupported = $this->quote([
            'collection_mode' => 'require_auto',
        ], gatewaySupportsSubscriptions: false);
        self::assertTrue($unsupported->blocked());
        self::assertContains('automatic_collection_unsupported_gateway', $unsupported->errors());

        // manual_only never projects to subscription even if gateway supports it.
        $manualOnly = $this->quote([
            'collection_mode' => 'manual_only',
        ], locale: 'pl_PL', gatewaySupportsSubscriptions: true);
        self::assertSame(CheckoutProjectionMode::ManualPaymentLink, $manualOnly->projectionMode());
        self::assertSame('en_US', $manualOnly->toCheckoutData()['disclosure']['source_locale']);
        self::assertTrue($manualOnly->toCheckoutData()['disclosure']['used_fallback']);
    }

    public function testLatePurchasePoliciesResolveToExplicitCheckoutPaths(): void
    {
        $payFull = $this->quote(['late_purchase_policy' => 'pay_full_now'], purchaseAt: '2026-10-01 10:00:00', gatewaySupportsSubscriptions: true);
        $blocked = $this->quote(['late_purchase_policy' => 'block_checkout'], purchaseAt: '2026-10-01 10:00:00', gatewaySupportsSubscriptions: true);
        $immediate = $this->quote(['late_purchase_policy' => 'deposit_with_immediate_balance_link'], purchaseAt: '2026-10-01 10:00:00', gatewaySupportsSubscriptions: true);

        self::assertSame(CheckoutProjectionMode::FullPayment, $payFull->projectionMode());
        self::assertSame(45000, $payFull->depositAmountMinor());
        self::assertSame(0, $payFull->balanceAmountMinor());
        self::assertSame(0, $payFull->trialDays());

        self::assertSame(CheckoutProjectionMode::Blocked, $blocked->projectionMode());
        self::assertContains('late_purchase_blocked', $blocked->errors());

        self::assertSame(CheckoutProjectionMode::ImmediateManualPaymentLink, $immediate->projectionMode());
        self::assertSame(20000, $immediate->depositAmountMinor());
        self::assertSame(25000, $immediate->balanceAmountMinor());
    }

    public function testInvalidAmountCombinationsBlockQuoteExplicitly(): void
    {
        // Zero balance when fixed deposit == product total.
        $zeroBalance = $this->quote([
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'remaining',
        ], item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 20000,
            'payment_type' => 'onetime',
        ]);
        self::assertTrue($zeroBalance->blocked());
        self::assertContains('invalid_balance_amount', $zeroBalance->errors());

        // Fixed deposit + fixed balance exceeding total.
        $overflow = $this->quote([
            'deposit_type' => 'fixed',
            'deposit_amount' => 25000,
            'balance_type' => 'fixed',
            'balance_amount' => 25000,
        ], item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 45000,
            'payment_type' => 'onetime',
        ]);
        self::assertTrue($overflow->blocked());
        self::assertContains('plan_amounts_exceed_total', $overflow->errors());

        // Zero product total.
        $zeroProduct = $this->quote([], item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 0,
            'payment_type' => 'onetime',
        ]);
        self::assertTrue($zeroProduct->blocked());
        self::assertContains('invalid_product_total', $zeroProduct->errors());
    }

    public function testCartProjectionPreservesDivisibleQuantityAndCollapsesNonDivisibleQuantityToProtectMinorUnits(): void
    {
        $projection = new CartProjection();

        // Divisible quantity (2 x 45000, deposit 20000/ea -> 40000, balance 50000) preserves qty=2.
        $divisibleManual = $this->quote(item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 2,
            'unit_price' => 45000,
            'payment_type' => 'onetime',
        ], gatewaySupportsSubscriptions: false);
        $planItem = new CartPlanItem(0, $divisibleManual->item(), PlanConfig::fromArray($this->validEnabledConfig()));
        $projectedManual = $projection->project([$divisibleManual->item()->raw()], $planItem, $divisibleManual);

        self::assertSame(2, $projectedManual[0]['quantity']);
        self::assertSame(20000, $projectedManual[0]['unit_price']);
        self::assertSame(40000, $projectedManual[0]['subtotal']);
        self::assertSame('yes', $projectedManual[0]['other_info']['is_price_locked']);

        // Non-divisible total: qty=3, unit_price=10001 -> total=30003, 33% deposit=9900 (div by 3 = 3300),
        // balance=20103 (div by 3 = 6701). Try qty=3, unit_price=10000 -> total=30000, 33% deposit=9900,
        // vs qty=3, unit_price=3334 -> total=10002, 33% deposit=3300, balance=6702 -> try qty=3, unit=1001 -> total=3003, 10% = 300, balance=2703 -> try qty=3, unit=1000 -> 3000, 33% = 990 -> try qty=2, unit=1001 -> total=2002, 33% = floor(660.66) = 660, balance = 1342 -> try qty=2, unit=1005 -> total=2010, 33% = 663 (ODD! not div by 2!).
        $nonDivisibleAuto = $this->quote([
            'deposit_type' => 'percent',
            'deposit_percent' => 33,
            'collection_mode' => 'prefer_auto',
        ], item: [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 2,
            'unit_price' => 1005,
            'payment_type' => 'onetime',
        ], gatewaySupportsSubscriptions: true);

        self::assertSame(2010, $nonDivisibleAuto->productTotalMinor());
        self::assertSame(663, $nonDivisibleAuto->depositAmountMinor());
        self::assertSame(1347, $nonDivisibleAuto->balanceAmountMinor());

        $nonDivPlanItem = new CartPlanItem(0, $nonDivisibleAuto->item(), PlanConfig::fromArray($this->validEnabledConfig()));
        $projectedSub = $projection->project([$nonDivisibleAuto->item()->raw()], $nonDivPlanItem, $nonDivisibleAuto);

        // Must collapse to quantity=1 so FluentCart charges exact 663 signup_fee and 1347 recurring without cent loss.
        self::assertSame(1, $projectedSub[0]['quantity']);
        self::assertSame(1347, $projectedSub[0]['unit_price']);
        self::assertSame(1347, $projectedSub[0]['subtotal']);
        self::assertSame(663, $projectedSub[0]['other_info']['signup_fee']);
        self::assertSame(1, $projectedSub[0]['other_info']['times']);
        self::assertSame('yes', $projectedSub[0]['other_info']['is_price_locked']);
        self::assertSame(1, $projectedSub[0]['other_info']['fchub_payment_plan_projected_quantity']);
    }

    public function testQuotePropagatesPlanLabelAndExplicitEmptyReminderArrays(): void
    {
        $quote = $this->quote([
            'label' => 'VIP Split',
            'texts' => [
                'default_locale' => 'en_US',
                'label' => ['en_US' => 'VIP Split'],
            ],
            'reminder_days_before' => [],
            'overdue_days_after' => [],
            'retry_days_after_failure' => [2, -1, 0, 2],
        ]);
        $checkoutData = $quote->toCheckoutData();

        self::assertSame('VIP Split', $checkoutData['plan_label']);
        self::assertSame([], $checkoutData['reminder_days_before']);
        self::assertSame([], $checkoutData['overdue_days_after']);
        self::assertSame([2], $checkoutData['retry_days_after_failure']);
    }

    public function testCartPlanDetectorAppliesVariationOverridesRejectsNativeSubscriptionsAndAllowsCheapVariationFallback(): void
    {
        $wpdb = new FakeWpdb();
        $repo = new ProductPlanConfigRepository($wpdb);
        $repo->save(100, $this->validEnabledConfig([
            'collection_mode' => 'manual_only',
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'block_order_bumps' => false,
            'variation_overrides' => [
                202 => [
                    'deposit_amount' => 10000,
                ],
                203 => [
                    'enabled' => false,
                ],
            ],
        ]));
        $repo->save(200, $this->validEnabledConfig([
            'collection_mode' => 'manual_only',
            'deposit_type' => 'fixed',
            'deposit_amount' => 15000,
        ]));

        $detector = new CartPlanDetector(new ProductPlanResolver($repo));

        // Variation override changes deposit amount for variation 202.
        $overrideDetection = $detector->detect([[
            'post_id' => 100,
            'object_id' => 202,
            'quantity' => 1,
            'unit_price' => 45000,
            'payment_type' => 'onetime',
        ]]);
        self::assertTrue($overrideDetection->valid());
        self::assertSame(10000, $overrideDetection->single()?->config()->int('deposit_amount'));

        // Disabled variation override skips plan cleanly.
        $disabledVar = $detector->detect([[
            'post_id' => 100,
            'object_id' => 203,
            'quantity' => 1,
            'unit_price' => 45000,
            'payment_type' => 'onetime',
        ]]);
        self::assertTrue($disabledVar->valid());
        self::assertNull($disabledVar->single());

        // Cheap variation where fixed deposit >= price is skipped (falls back to full payment).
        $cheapVar = $detector->detect([[
            'post_id' => 100,
            'object_id' => 201,
            'quantity' => 1,
            'unit_price' => 15000,
            'payment_type' => 'onetime',
        ]]);
        self::assertTrue($cheapVar->valid());
        self::assertNull($cheapVar->single());

        // Native subscription product is explicitly rejected.
        $subProduct = $detector->detect([[
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 45000,
            'payment_type' => 'subscription',
        ]]);
        self::assertFalse($subProduct->valid());
        self::assertContains('native_subscription_product_not_supported', $subProduct->errors());

        // Two payment-plan items in the same cart are rejected.
        $twoPlans = $detector->detect([
            ['post_id' => 100, 'object_id' => 200, 'quantity' => 1, 'unit_price' => 45000, 'payment_type' => 'onetime'],
            ['post_id' => 200, 'object_id' => 300, 'quantity' => 1, 'unit_price' => 45000, 'payment_type' => 'onetime'],
        ]);
        self::assertFalse($twoPlans->valid());

        // Fee / signup_fee line items do not falsely trigger mixed-cart block.
        $withFee = $detector->detect([
            ['post_id' => 100, 'object_id' => 200, 'quantity' => 1, 'unit_price' => 45000, 'payment_type' => 'onetime'],
            ['post_id' => 999, 'object_id' => 999, 'quantity' => 1, 'unit_price' => 500, 'payment_type' => 'fee'],
        ]);
        self::assertTrue($withFee->valid());
        self::assertSame(1, $withFee->totalCartItems());
    }

    /**
     * @param array<string, mixed> $configOverrides
     * @param array<string, mixed> $item
     */
    private function quote(
        array $configOverrides = [],
        string $purchaseAt = '2026-04-24 10:00:00',
        string $locale = 'en_US',
        bool $gatewaySupportsSubscriptions = false,
        array $item = [
            'post_id' => 100,
            'object_id' => 200,
            'quantity' => 1,
            'unit_price' => 45000,
            'payment_type' => 'onetime',
        ],
    ): CheckoutQuote {
        $cartItem = CartItemContext::fromArray($item);
        self::assertNotNull($cartItem);

        return (new QuoteCalculator(new DueDateResolver(), new MerchantTextResolver()))->quote(
            $cartItem,
            PlanConfig::fromArray($this->validEnabledConfig($configOverrides)),
            new DateTimeImmutable($purchaseAt, new DateTimeZone('UTC')),
            'Europe/Warsaw',
            $locale,
            'stripe',
            $gatewaySupportsSubscriptions,
            'EUR',
        );
    }
}
