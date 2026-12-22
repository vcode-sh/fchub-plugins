<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Balance;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\NativeBalancePaymentHooks;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;

final class NativeBalancePaymentLinkGuardTest extends PluginTestCase
{
    private FakeWpdb $wpdb;
    private ScheduleRepository $schedules;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $this->schedules = new ScheduleRepository($this->wpdb);
    }

    public function testAllowsOwnedPayableBalanceLinkAndReturnsLockedCartFlags(): void
    {
        [$schedule, $order] = $this->scheduleAndBalanceOrder();
        $guard = new NativeBalancePaymentLinkGuard($this->schedules);

        // Exact payable_from_gmt boundary (due_at_gmt = 2026-09-15 07:30:00) is allowed.
        $result = $guard->guardCustomCheckout($order, [
            'now_gmt' => '2026-09-15 07:30:00',
            'customer_id' => 301,
            'user_id' => 401,
        ]);

        self::assertSame((int) $schedule['id'], $result->scheduleId());
        self::assertSame((int) $order->id, $result->orderId());
        self::assertSame(25000, $result->amount());
        self::assertSame('EUR', $result->currency());
        self::assertSame([
            'is_locked' => 'yes',
            'disable_coupons' => 'yes',
            'fchub_payment_plan_balance' => [
                'schedule_id' => (int) $schedule['id'],
                'balance_order_id' => (int) $order->id,
                'amount' => 25000,
                'currency' => 'EUR',
            ],
        ], $result->cartFlags());
    }

    public function testRejectsTamperedAmountPartialPaymentWrongRoleAndMismatchedBalanceOrderId(): void
    {
        $guard = new NativeBalancePaymentLinkGuard($this->schedules);

        [, $tamperedAmount] = $this->scheduleAndBalanceOrder([], ['id' => 801, 'total_amount' => 100]);
        [, $partiallyPaid] = $this->scheduleAndBalanceOrder([], ['id' => 802, 'total_paid' => 5000]);
        [, $paidOrder] = $this->scheduleAndBalanceOrder([], ['id' => 803, 'payment_status' => 'paid', 'total_paid' => 25000]);

        $depositOrder = new Order(['id' => 804, 'total_amount' => 25000, 'total_paid' => 0, 'payment_status' => 'pending']);
        $depositOrder->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Deposit->value);

        [$otherSchedule, $mismatchedOrder] = $this->scheduleAndBalanceOrder([], ['id' => 805]);
        $this->schedules->update((int) $otherSchedule['id'], ['balance_order_id' => 9999]);

        $this->assertRejected($guard, $tamperedAmount, 'amount');
        $this->assertRejected($guard, $partiallyPaid, 'partial');
        $this->assertRejected($guard, $paidOrder, 'paid');
        $this->assertRejected($guard, $depositOrder, 'not a payment-plan balance order');
        $this->assertRejected($guard, $mismatchedOrder, 'not found');
    }

    public function testAllowsExclusiveTaxBalanceOrderAndRejectsMismatchedTaxTotal(): void
    {
        $guard = new NativeBalancePaymentLinkGuard($this->schedules);

        // Exclusive tax computed by FluentCart on a prior checkout attempt: subtotal=25000, tax_total=5750, total_amount=30750.
        [$schedule, $exclusiveTaxOrder] = $this->scheduleAndBalanceOrder([], [
            'id' => 806,
            'subtotal' => 25000,
            'tax_total' => 5750,
            'total_amount' => 30750,
        ]);

        $result = $guard->guardCustomCheckout($exclusiveTaxOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 301,
            'user_id' => 401,
        ]);
        self::assertSame((int) $schedule['id'], $result->scheduleId());
        self::assertSame(25000, $result->amount());

        // Tampered total that does not equal subtotal + tax_total MUST still be rejected.
        [, $tamperedTaxOrder] = $this->scheduleAndBalanceOrder([], [
            'id' => 807,
            'subtotal' => 25000,
            'tax_total' => 5750,
            'total_amount' => 30850,
        ]);
        $this->assertRejected($guard, $tamperedTaxOrder, 'amount');
    }

    public function testRejectsCanceledPaidExpiredAndMarksNewlyExpiredScheduleAtExactBoundary(): void
    {
        $guard = new NativeBalancePaymentLinkGuard($this->schedules);

        [, $canceledOrder] = $this->scheduleAndBalanceOrder(['status' => ScheduleStatus::Canceled->value], ['id' => 810]);
        [, $paidScheduleOrder] = $this->scheduleAndBalanceOrder(['status' => ScheduleStatus::Paid->value], ['id' => 811]);
        [, $expiredStatusOrder] = $this->scheduleAndBalanceOrder(['status' => ScheduleStatus::Expired->value], ['id' => 812]);
        [$expiringSchedule, $exactExpiryOrder] = $this->scheduleAndBalanceOrder([
            'expires_at_gmt' => '2026-09-16 07:30:00',
        ], ['id' => 813]);

        $this->assertRejected($guard, $canceledOrder, 'canceled');
        $this->assertRejected($guard, $paidScheduleOrder, 'paid');
        $this->assertRejected($guard, $expiredStatusOrder, 'expired');
        $this->assertRejected($guard, $expiredStatusOrder, 'contact the shop');

        // Exact boundary expires_at_gmt == now_gmt MUST reject and transition schedule to expired.
        $this->assertRejected($guard, $exactExpiryOrder, 'expired', [
            'now_gmt' => '2026-09-16 07:30:00',
        ]);
        self::assertSame(ScheduleStatus::Expired->value, $this->schedules->find((int) $expiringSchedule['id'])['status']);
    }

    public function testRejectsBalanceLinksBeforePayableWindowStarts(): void
    {
        $guard = new NativeBalancePaymentLinkGuard($this->schedules);
        [, $order] = $this->scheduleAndBalanceOrder([
            'config' => [
                'balance_order' => [
                    'payable_from_gmt' => '2026-09-16 07:30:00',
                    'expires_at_gmt' => '2026-10-16 07:30:00',
                ],
            ],
        ], ['id' => 814]);

        $this->assertRejected($guard, $order, 'becomes payable', [
            'now_gmt' => '2026-09-16 07:29:59',
        ]);
    }

    public function testEnforcesCustomerUserAndGuestTokenAuthorizationBoundaries(): void
    {
        $guard = new NativeBalancePaymentLinkGuard($this->schedules);

        // 1. Customer with an account (user_id = 401): the owner needs no token, anyone else does.
        [, $ownedOrder] = $this->scheduleAndBalanceOrder([
            'customer_id' => 301,
            'user_id' => 401,
            'config' => [
                'balance_order' => [
                    'guest_token_hash' => hash('sha256', 'valid-guest-token'),
                ],
            ],
        ], ['id' => 820]);

        foreach (['', 'wrong-token'] as $token) {
            $this->assertRejected($guard, $ownedOrder, 'sign in with the account you used to order', [
                'customer_id' => 999,
                'user_id' => 999,
                'guest_token' => $token,
            ]);
        }
        // The emailed token pays signed out, and also in a browser where somebody else is signed in.
        foreach ([0, 999] as $visitorId) {
            self::assertSame(820, $guard->guardCustomCheckout($ownedOrder, [
                'now_gmt' => '2026-09-15 08:00:00',
                'customer_id' => $visitorId,
                'user_id' => $visitorId,
                'guest_token' => 'valid-guest-token',
            ])->orderId());
        }
        // Matching by user_id alone succeeds.
        self::assertSame(820, $guard->guardCustomCheckout($ownedOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 0,
            'user_id' => 401,
        ])->orderId());
        // Matching by customer_id alone succeeds.
        self::assertSame(820, $guard->guardCustomCheckout($ownedOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 301,
            'user_id' => 0,
        ])->orderId());
        // Anonymous with wrong/missing token rejected.
        foreach (['', 'wrong-token'] as $token) {
            $this->assertRejected($guard, $ownedOrder, 'sign in to your account, or ask the shop', [
                'customer_id' => 0,
                'user_id' => 0,
                'guest_token' => $token,
            ]);
        }

        // 2. Guest schedule (user_id = null): valid guest token works both anonymously AND if buyer later logs in.
        [, $guestOrder] = $this->scheduleAndBalanceOrder([
            'customer_id' => 301,
            'user_id' => null,
            'config' => [
                'balance_order' => [
                    'guest_token_hash' => hash('sha256', 'guest-email-token'),
                ],
            ],
        ], ['id' => 830, 'user_id' => 0]);

        self::assertSame(830, $guard->guardCustomCheckout($guestOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 0,
            'user_id' => 0,
            'guest_token' => 'guest-email-token',
        ])->orderId());

        self::assertSame(830, $guard->guardCustomCheckout($guestOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 888,
            'user_id' => 999,
            'guest_token' => 'guest-email-token',
        ])->orderId());

        $this->assertRejected($guard, $guestOrder, 'different account', [
            'customer_id' => 888,
            'user_id' => 999,
            'guest_token' => 'wrong-token',
        ]);
    }

    public function testCustomCheckoutHookIgnoresRegularOrdersAllowsOwnerAndBlocksUnauthorizedAccess(): void
    {
        $events = new EventRepository($this->wpdb);
        $clock = new Clock(new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC')));
        $hooks = new NativeBalancePaymentHooks(
            $this->schedules,
            $events,
            $clock,
            new NativeBalanceOrderFactory($this->schedules),
            new NativeBalancePaymentLinkGuard($this->schedules),
            new BalanceCompletionService($this->schedules, $events),
        );
        $hooks->register();

        self::assertArrayNotHasKey('fluent_cart/payments/after_payment_paid', $GLOBALS['_fchub_payment_plans_test_actions']);

        new Order([
            'id' => 840,
            'uuid' => 'regular-order-840',
            'status' => 'pending',
            'payment_status' => 'pending',
            'total_amount' => 10000,
        ]);
        // Regular non-balance order must pass through without wp_die().
        $hooks->guardCustomCheckoutLink(['order_hash' => 'regular-order-840']);

        [, $balanceOrder] = $this->scheduleAndBalanceOrder([
            'customer_id' => 301,
            'user_id' => null,
        ], ['id' => 841, 'uuid' => 'balance-order-841']);
        new Customer(['id' => 301, 'user_id' => 505, 'email' => 'owner@example.com']);

        // Owner resolved via Customer::user_id passes cleanly.
        $GLOBALS['_fchub_payment_plans_test_current_user_id'] = 505;
        $hooks->guardCustomCheckoutLink(['order_hash' => $balanceOrder->uuid]);

        // Unrelated logged-in user without guest token MUST be blocked via wp_die() (\RuntimeException in stub).
        $GLOBALS['_fchub_payment_plans_test_current_user_id'] = 999;
        $this->expectException(\RuntimeException::class);
        $hooks->guardCustomCheckoutLink(['order_hash' => $balanceOrder->uuid]);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function assertRejected(
        NativeBalancePaymentLinkGuard $guard,
        Order $order,
        string $messageNeedle,
        array $context = [],
    ): void {
        try {
            $guard->guardCustomCheckout($order, array_replace([
                'now_gmt' => '2026-09-15 08:00:00',
                'customer_id' => 301,
                'user_id' => 401,
            ], $context));
            self::fail("Expected guardCustomCheckout to reject with message containing '{$messageNeedle}'.");
        } catch (\DomainException $exception) {
            self::assertStringContainsString($messageNeedle, strtolower($exception->getMessage()));
        }
    }

    /**
     * @param array<string, mixed> $scheduleOverrides
     * @param array<string, mixed> $orderOverrides
     * @return array{0: array<string, mixed>, 1: Order}
     */
    private function scheduleAndBalanceOrder(array $scheduleOverrides = [], array $orderOverrides = []): array
    {
        $order = new Order(array_replace([
            'id' => 800,
            'customer_id' => 301,
            'user_id' => 401,
            'uuid' => 'balance-order-800',
            'status' => 'pending',
            'payment_status' => 'pending',
            'type' => 'payment',
            'currency' => 'EUR',
            'total_amount' => 25000,
            'total_paid' => 0,
            'customer' => (object) ['id' => 301, 'user_id' => 401],
        ], $orderOverrides));
        $id = $this->schedules->insert(array_replace_recursive([
            'uuid' => 'schedule-balance-' . $order->id,
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => 900 + $order->id,
            'balance_order_id' => $order->id,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_engine' => 'native_payment_link',
            'created_at_gmt' => '2026-09-01 08:00:00',
            'expires_at_gmt' => '2026-09-16 07:30:00',
            'config' => [
                'checkout_snapshot' => [
                    'allow_early_payment' => false,
                ],
            ],
        ], $scheduleOverrides));
        $schedule = $this->schedules->find($id);
        self::assertNotNull($schedule);
        $order->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $id);
        $order->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        return [$schedule, $order];
    }
}
