<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Balance;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\FluentCart\GuestBalanceReceiptHooks;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;

final class GuestBalanceReceiptHooksTest extends PluginTestCase
{
    private FakeWpdb $wpdb;
    private ScheduleRepository $schedules;
    private BalanceOrderLinkService $links;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $this->schedules = new ScheduleRepository($this->wpdb);
        $this->links = new BalanceOrderLinkService($this->schedules, new BalanceOrderSchedulePolicy());
    }

    public function testRepeatedGuestReceiptRendersReturnStableHmacTokenWithoutExtraDbWritesAndPassGuard(): void
    {
        [$depositOrder, $balanceOrder] = $this->seedGuestSchedule(980, 981, '2026-09-15 07:30:00', 'manual_required');
        $hooks = new GuestBalanceReceiptHooks(
            $this->schedules,
            $this->links,
            new Clock(new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))),
        );

        ob_start();
        $hooks->render(['order' => $depositOrder]);
        $firstHtml = (string) ob_get_clean();

        $queriesAfterFirst = count($this->wpdb->queries);

        ob_start();
        $hooks->render(['order' => $depositOrder]);
        $secondHtml = (string) ob_get_clean();

        self::assertSame($firstHtml, $secondHtml);
        self::assertSame($queriesAfterFirst, count($this->wpdb->queries));
        self::assertStringContainsString('fluent-cart=custom_checkout', $firstHtml);

        preg_match('/' . preg_quote(Constants::BALANCE_GUEST_TOKEN_QUERY_ARG, '/') . '=([a-f0-9]+)/', $firstHtml, $matches);
        $token = $matches[1] ?? '';
        self::assertNotSame('', $token);

        $guard = new NativeBalancePaymentLinkGuard($this->schedules);
        $result = $guard->guardCustomCheckout($balanceOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 0,
            'user_id' => 0,
            'guest_token' => $token,
        ]);
        self::assertSame($balanceOrder->id, $result->orderId());
    }

    public function testRotatingGuestTokenInvalidatesOldTokenAndAcceptsNewToken(): void
    {
        [, $balanceOrder, $scheduleId] = $this->seedGuestSchedule(982, 983, '2026-09-15 07:30:00', 'manual_required');
        $schedule = $this->schedules->find($scheduleId);
        self::assertIsArray($schedule);

        $first = $this->links->ensureGuestToken($schedule);
        self::assertNotSame('', $first['token']);

        $rotated = $this->links->rotateGuestToken($first['schedule']);
        self::assertNotSame('', $rotated['token']);
        self::assertNotSame($first['token'], $rotated['token']);

        $guard = new NativeBalancePaymentLinkGuard($this->schedules);

        // New token passes guard.
        self::assertSame($balanceOrder->id, $guard->guardCustomCheckout($balanceOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 0,
            'user_id' => 0,
            'guest_token' => $rotated['token'],
        ])->orderId());

        // Old token MUST now be rejected.
        $this->expectException(\DomainException::class);
        $guard->guardCustomCheckout($balanceOrder, [
            'now_gmt' => '2026-09-15 08:00:00',
            'customer_id' => 0,
            'user_id' => 0,
            'guest_token' => $first['token'],
        ]);
    }

    public function testNewLinksKeepWorkingAfterTheSiteKeysChangeAndSoDoTheOldOnes(): void
    {
        [, $balanceOrder, $scheduleId] = $this->seedGuestSchedule(984, 988, '2026-09-15 07:30:00', 'manual_required');
        $schedule = $this->schedules->find($scheduleId);
        self::assertIsArray($schedule);
        // A token emailed while the site had other secret keys: only its hash is known now.
        $schedule['config']['balance_order']['guest_token_hash'] = hash('sha256', 'token-from-first-email');
        $this->schedules->update($scheduleId, ['config' => $schedule['config']]);

        $second = $this->links->ensureGuestToken((array) $this->schedules->find($scheduleId))['token'];
        $third = $this->links->ensureGuestToken((array) $this->schedules->find($scheduleId))['token'];
        self::assertNotSame('', $second);
        self::assertSame($second, $third);

        $guard = new NativeBalancePaymentLinkGuard($this->schedules);
        foreach (['token-from-first-email', $second] as $token) {
            self::assertSame($balanceOrder->id, $guard->guardCustomCheckout($balanceOrder, [
                'now_gmt' => '2026-09-15 08:00:00',
                'customer_id' => 0,
                'user_id' => 0,
                'guest_token' => $token,
            ])->orderId());
        }
    }

    public function testShowsAvailabilityDateWithoutDeadLinkBeforeGuestBalanceIsPayable(): void
    {
        [$depositOrder] = $this->seedGuestSchedule(970, 971, '2026-09-16 07:30:00', 'pending');

        ob_start();
        (new GuestBalanceReceiptHooks(
            $this->schedules,
            $this->links,
            new Clock(new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))),
        ))->render(['order' => $depositOrder]);
        $html = (string) ob_get_clean();

        self::assertStringContainsString('Sep 16, 2026', $html);
        self::assertStringContainsString('250.00 EUR', $html);
        self::assertStringNotContainsString('fluent-cart=custom_checkout', $html);
        self::assertStringNotContainsString(Constants::BALANCE_GUEST_TOKEN_QUERY_ARG, $html);
    }

    public function testAccountHolderReceiptCarriesTokenAndAutomaticCollectionOmitsPayButton(): void
    {
        $loggedInBalance = new Order(['id' => 985, 'uuid' => 'balance-order-985', 'payment_status' => 'pending', 'currency' => 'EUR', 'total_amount' => 25000]);
        $loggedInDeposit = new Order(['id' => 986, 'uuid' => 'deposit-order-986', 'payment_status' => 'paid']);
        $loggedInScheduleId = $this->schedules->insert([
            'uuid' => 'logged-in-manual-schedule',
            'status' => 'manual_required',
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => $loggedInDeposit->id,
            'balance_order_id' => $loggedInBalance->id,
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
            'config' => ['balance_order' => ['payable_from_gmt' => '2026-09-15 07:30:00']],
        ]);
        $loggedInDeposit->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $loggedInScheduleId);
        $loggedInDeposit->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Deposit->value);

        $autoDeposit = new Order(['id' => 987, 'uuid' => 'deposit-order-987', 'payment_status' => 'paid']);
        $autoScheduleId = $this->schedules->insert([
            'uuid' => 'auto-collection-schedule',
            'status' => 'auto_scheduled',
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => $autoDeposit->id,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 100000,
            'deposit_amount' => 20000,
            'balance_amount' => 80000,
            'due_at_gmt' => '2026-10-01 07:30:00',
            'due_at_local' => '2026-10-01 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_engine' => 'fluentcart_subscription',
        ]);
        $autoDeposit->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $autoScheduleId);
        $autoDeposit->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Deposit->value);

        $hooks = new GuestBalanceReceiptHooks(
            $this->schedules,
            $this->links,
            new Clock(new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'))),
        );

        ob_start();
        $hooks->render(['order' => $loggedInDeposit]);
        $loggedInHtml = (string) ob_get_clean();
        self::assertStringContainsString('250.00 EUR', $loggedInHtml);
        self::assertStringContainsString('fluent-cart=custom_checkout', $loggedInHtml);
        self::assertStringContainsString(Constants::BALANCE_GUEST_TOKEN_QUERY_ARG . '=', $loggedInHtml);

        ob_start();
        $hooks->render(['order' => $autoDeposit]);
        $autoHtml = (string) ob_get_clean();
        self::assertStringContainsString('800.00 EUR', $autoHtml);
        self::assertStringContainsString('Oct 1, 2026', $autoHtml);
        self::assertStringNotContainsString('fluent-cart=custom_checkout', $autoHtml);
    }

    /**
     * @return array{0: Order, 1: Order, 2: int}
     */
    private function seedGuestSchedule(int $balanceOrderId, int $depositOrderId, string $payableFromGmt, string $status): array
    {
        $balanceOrder = new Order([
            'id' => $balanceOrderId,
            'uuid' => 'balance-order-' . $balanceOrderId,
            'payment_status' => 'pending',
            'type' => 'payment',
            'currency' => 'EUR',
            'total_amount' => 25000,
            'total_paid' => 0,
        ]);
        $depositOrder = new Order([
            'id' => $depositOrderId,
            'uuid' => 'deposit-order-' . $depositOrderId,
            'payment_status' => 'paid',
            'type' => 'payment',
        ]);
        $scheduleId = $this->schedules->insert([
            'uuid' => 'guest-sched-' . $depositOrderId,
            'status' => $status,
            'customer_id' => 301,
            'user_id' => null,
            'deposit_order_id' => $depositOrder->id,
            'balance_order_id' => $balanceOrder->id,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => $payableFromGmt,
            'due_at_local' => $payableFromGmt,
            'due_timezone' => 'UTC',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'balance_order' => [
                    'payable_from_gmt' => $payableFromGmt,
                    'expires_at_gmt' => '2026-10-16 07:30:00',
                    'precreated_at_gmt' => '2026-09-15 07:30:00',
                ],
            ],
        ]);
        $depositOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        $depositOrder->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Deposit->value);
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        return [$depositOrder, $balanceOrder, $scheduleId];
    }
}
