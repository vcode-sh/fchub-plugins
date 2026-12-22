<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Domain\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Checkout\CheckoutProjectionMode;
use FChubPaymentPlans\Domain\Schedule\DepositScheduleCreator;
use FChubPaymentPlans\Domain\Schedule\PaidDepositOrder;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatePolicy;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Unit\Domain\DomainTestCase;

final class DepositScheduleCreatorTest extends DomainTestCase
{
    public function testCreatesDeterministicPayloadForPaidDepositOrderAndCheckoutSnapshot(): void
    {
        $creator = new DepositScheduleCreator();
        $order = $this->paidOrder();
        $snapshot = $this->checkoutSnapshot();

        $first = $creator->create($order, $snapshot);
        $second = $creator->create($order, $snapshot);
        $payload = $first->toArray();

        self::assertSame($payload, $second->toArray());
        self::assertSame(701, $payload['deposit_order_id']);
        self::assertSame(55, $payload['customer_id']);
        self::assertSame('deposit', $payload['config']['order']['role']);
        self::assertSame($payload['uuid'], $payload['config']['schedule_uuid']);
        self::assertSame(64, strlen((string) $payload['uuid']));
        self::assertSame($first->idempotencyKey(), $payload['config']['idempotency']['key']);
        self::assertNotSame('', $first->idempotencyKey());
    }

    public function testChoosesInitialStatusAndCollectionEngineByProjectionModeAndEarlyPayment(): void
    {
        $creator = new DepositScheduleCreator();

        $manualBlocked = $creator->create(
            $this->paidOrder(),
            $this->checkoutSnapshot([
                'projection_mode' => CheckoutProjectionMode::ManualPaymentLink->value,
                'allow_early_payment' => false,
            ]),
        )->toArray();
        self::assertSame(ScheduleStatus::Pending->value, $manualBlocked['status']);
        self::assertSame('native_payment_link', $manualBlocked['collection_engine']);
        self::assertSame($manualBlocked['due_at_gmt'], $manualBlocked['config']['balance_order']['payable_from_gmt']);

        $manualEarly = $creator->create(
            $this->paidOrder(),
            $this->checkoutSnapshot([
                'projection_mode' => CheckoutProjectionMode::ManualPaymentLink->value,
                'allow_early_payment' => true,
            ]),
        )->toArray();
        self::assertSame(ScheduleStatus::Pending->value, $manualEarly['status']);
        self::assertSame($manualEarly['created_at_gmt'], $manualEarly['config']['balance_order']['payable_from_gmt']);

        $immediateLate = $creator->create(
            $this->paidOrder(),
            $this->checkoutSnapshot([
                'projection_mode' => CheckoutProjectionMode::ImmediateManualPaymentLink->value,
                'late_purchase_policy' => 'deposit_with_immediate_balance_link',
                'late_purchase' => [
                    'late' => true,
                    'policy' => 'deposit_with_immediate_balance_link',
                    'action' => 'create_immediate_balance_link',
                ],
            ]),
        )->toArray();
        self::assertSame(ScheduleStatus::ManualRequired->value, $immediateLate['status']);

        $native = $creator->create(
            $this->paidOrder([
                'fluentcart_subscription_id' => 909,
                'native_subscription_uuid' => 'sub_abc',
                'native_subscription_status' => 'active',
            ]),
            $this->checkoutSnapshot([
                'projection_mode' => CheckoutProjectionMode::NativeSubscription->value,
                'gateway_supports_subscriptions' => true,
            ]),
        )->toArray();
        self::assertSame(ScheduleStatus::AutoScheduled->value, $native['status']);
        self::assertSame('fluentcart_subscription', $native['collection_engine']);
        self::assertSame(909, $native['fluentcart_subscription_id']);
        self::assertSame('sub_abc', $native['native_subscription_uuid']);
    }

    public function testPreservesImmutableCommercialSnapshotAndNormalizesCurrencyToUppercase(): void
    {
        $payload = (new DepositScheduleCreator())->create(
            $this->paidOrder(),
            $this->checkoutSnapshot([
                'product_id' => 400,
                'variation_id' => 401,
                'original_quantity' => 2,
                'product_profile' => [
                    'plan_kind' => 'trip',
                    'due_rule_type' => 'days_before_event',
                    'due_rule_value' => '45',
                    'late_purchase_policy' => 'deposit_with_immediate_balance_link',
                    'capacity_policy' => 'use_fluentcart_stock',
                    'event' => [
                        'start_at_gmt' => '2026-12-20 08:00:00',
                        'end_at_gmt' => '2026-12-27 18:00:00',
                        'timezone' => 'Europe/Warsaw',
                        'label' => 'Winter trip',
                    ],
                ],
                'currency' => 'pln',
                'product_total' => 120000,
                'deposit_amount' => 30000,
                'balance_amount' => 90000,
                'tax_amount' => 2300,
                'shipping_amount' => 500,
                'fee_amount' => 100,
                'due_at_gmt' => '2026-11-05 08:00:00',
                'due_at_local' => '2026-11-05 09:00',
                'due_timezone' => 'Europe/Warsaw',
                'payment_method' => 'stripe',
                'collection_mode' => 'prefer_auto',
                'projection_mode' => 'native_subscription',
                'gateway_supports_subscriptions' => true,
                'trial_days' => 195,
                'fingerprint' => 'trip-fingerprint',
            ]),
        )->toArray();

        self::assertSame('PLN', $payload['currency']);
        self::assertSame(120000, $payload['product_total']);
        self::assertSame(30000, $payload['deposit_amount']);
        self::assertSame(90000, $payload['balance_amount']);
        self::assertSame(2300, $payload['tax_amount']);
        self::assertSame(500, $payload['shipping_amount']);
        self::assertSame(100, $payload['fee_amount']);
        self::assertSame('2026-12-20 08:00:00', $payload['event_start_at_gmt']);
        self::assertSame('2026-12-27 18:00:00', $payload['event_end_at_gmt']);
        self::assertSame(2, $payload['config']['product']['original_quantity']);
        self::assertSame('trip-fingerprint', $payload['config']['checkout_snapshot']['fingerprint']);
    }

    public function testFixedDateUsesPaidDepositClockTimeAndDaysAfterPurchaseRecalculatesFromPaidAt(): void
    {
        $creator = new DepositScheduleCreator();

        $fixed = $creator->create(
            $this->paidOrder(['paid_at_gmt' => '2026-04-24 10:05:00']),
            $this->checkoutSnapshot([
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'due_at_gmt' => '2026-09-15 07:30:00',
                'due_at_local' => '2026-09-15 09:30:00',
                'due_timezone' => 'Europe/Warsaw',
            ]),
        )->toArray();
        self::assertSame('2026-09-15 10:05:00', $fixed['due_at_gmt']);
        self::assertSame('2026-09-15 12:05:00', $fixed['due_at_local']);
        // Original checkout snapshot stays immutable for audit trail.
        self::assertSame('2026-09-15 09:30:00', $fixed['config']['checkout_snapshot']['due_at_local']);

        // Offline deposit paid 5 days after checkout -> 14 days after paid_at (Apr 29 + 14d = May 13).
        $relative = $creator->create(
            $this->paidOrder(['paid_at_gmt' => '2026-04-29 10:00:00']),
            $this->checkoutSnapshot([
                'due_rule_type' => 'days_after_purchase',
                'due_rule_value' => '14',
                'due_at_gmt' => '2026-05-08 10:00:00',
                'due_at_local' => '2026-05-08 12:00:00',
                'due_timezone' => 'Europe/Warsaw',
            ]),
        )->toArray();
        self::assertSame('2026-05-13 10:00:00', $relative['due_at_gmt']);
        self::assertSame('2026-05-13 12:00:00', $relative['due_at_local']);
    }

    public function testScheduleStatePolicyNeverReopensTerminalStatesAndCancelsAllNonTerminalStates(): void
    {
        $policy = new ScheduleStatePolicy();
        $terminal = [ScheduleStatus::Paid, ScheduleStatus::Canceled, ScheduleStatus::Expired];

        foreach (ScheduleStatus::cases() as $status) {
            if (in_array($status, $terminal, true)) {
                self::assertSame($status, $policy->statusAfterPreBalanceRefund($status), $status->value);
                self::assertSame($status, $policy->statusAfterPreBalanceCancel($status), $status->value);
            } else {
                self::assertSame(ScheduleStatus::Canceled, $policy->statusAfterPreBalanceRefund($status), $status->value);
                self::assertSame(ScheduleStatus::Canceled, $policy->statusAfterPreBalanceCancel($status), $status->value);
            }
        }
    }

    public function testRetryPlannerSanitizesRetryDaysAndStopsAtExhaustion(): void
    {
        $planner = new RetryPlanner();
        $now = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));

        // Default [1, 3, 7] sequence.
        self::assertSame('2026-09-16 08:00:00', $planner->nextRetryAt(['attempt_count' => 0], $now));
        self::assertSame('2026-09-18 08:00:00', $planner->nextRetryAt(['attempt_count' => 1], $now));
        self::assertSame('2026-09-22 08:00:00', $planner->nextRetryAt(['attempt_count' => 2], $now));
        self::assertNull($planner->nextRetryAt(['attempt_count' => 3], $now));

        // Custom list deduplicates and drops non-positive/non-numeric entries.
        $schedule = [
            'attempt_count' => 0,
            'config' => [
                'checkout_snapshot' => [
                    'retry_days_after_failure' => [0, -2, 'bad', 2, 2, 5],
                ],
            ],
        ];
        self::assertSame('2026-09-17 08:00:00', $planner->nextRetryAt($schedule, $now));
        $schedule['attempt_count'] = 1;
        self::assertSame('2026-09-20 08:00:00', $planner->nextRetryAt($schedule, $now));
        $schedule['attempt_count'] = 2;
        self::assertNull($planner->nextRetryAt($schedule, $now));

        // Explicit empty list disables automatic retries.
        self::assertNull($planner->nextRetryAt([
            'attempt_count' => 0,
            'config' => ['checkout_snapshot' => ['retry_days_after_failure' => []]],
        ], $now));
    }

    public function testBalanceOrderSchedulePolicyResolvesWindowsBoundariesAndRescheduleRecalculation(): void
    {
        $policy = new BalanceOrderSchedulePolicy();

        // Late purchase immediate anchors BOTH payable_from and expires_at to created_at_gmt.
        $immediate = $policy->resolveFromCheckoutSnapshot([
            'allow_early_payment' => false,
            'payment_link_ttl_days' => 14,
            'late_purchase_policy' => 'deposit_with_immediate_balance_link',
            'late_purchase' => ['late' => true, 'action' => 'create_immediate_balance_link'],
        ], '2026-09-20 10:00:00', '2026-09-01 10:00:00');
        self::assertTrue($immediate['late_purchase_immediate']);
        self::assertSame('2026-09-20 10:00:00', $immediate['payable_from_gmt']);
        self::assertSame('2026-10-04 10:00:00', $immediate['expires_at_gmt']);

        // Reschedule ignores stale persisted config.balance_order values.
        $rescheduled = $policy->resolveForRescheduled([
            'created_at_gmt' => '2026-04-24 10:00:00',
            'due_at_gmt' => '2026-09-15 07:30:00',
            'config' => [
                'checkout_snapshot' => ['allow_early_payment' => false, 'payment_link_ttl_days' => 10],
                'balance_order' => [
                    'payable_from_gmt' => '2026-09-15 07:30:00',
                    'expires_at_gmt' => '2026-09-25 07:30:00',
                ],
            ],
        ], '2026-11-01 09:00:00');
        self::assertSame('2026-11-01 09:00:00', $rescheduled['payable_from_gmt']);
        self::assertSame('2026-11-11 09:00:00', $rescheduled['expires_at_gmt']);

        // Exact boundary checks for isPayable (<=) and isExpired (<=).
        $schedule = [
            'due_at_gmt' => '2026-09-15 07:30:00',
            'config' => [
                'balance_order' => [
                    'payable_from_gmt' => '2026-09-15 07:30:00',
                    'expires_at_gmt' => '2026-10-15 07:30:00',
                ],
            ],
        ];
        self::assertFalse($policy->isPayable($schedule, '2026-09-15 07:29:59'));
        self::assertTrue($policy->isPayable($schedule, '2026-09-15 07:30:00'));
        self::assertFalse($policy->isExpired($schedule, '2026-10-15 07:29:59'));
        self::assertTrue($policy->isExpired($schedule, '2026-10-15 07:30:00'));
    }

    public function testScheduleLockManagerBlocksConcurrentWorkerUntilTtlExpiresAndReleasesOnlyMatchingToken(): void
    {
        $wpdb = new FakeWpdb();
        $schedules = new ScheduleRepository($wpdb);
        $id = $schedules->insert([
            'uuid' => 'lock-sched-1',
            'customer_id' => 1,
            'deposit_order_id' => 1001,
            'product_id' => 10,
            'variation_id' => 20,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);
        $manager = new ScheduleLockManager($schedules);
        $schedule = $schedules->find($id);
        self::assertIsArray($schedule);

        $t0 = new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC'));
        $token1 = $manager->acquire($schedule, $t0, 600);
        self::assertNotNull($token1);

        // Concurrent acquisition before TTL expires fails.
        self::assertNull($manager->acquire($schedule, $t0->modify('+5 minutes'), 600));

        // Release with wrong token does NOT unlock.
        $manager->release($id, 'wrong-token');
        self::assertNull($manager->acquire($schedule, $t0->modify('+6 minutes'), 600));

        // Stale lock after TTL can be stolen by a new worker.
        $token2 = $manager->acquire($schedule, $t0->modify('+11 minutes'), 600);
        self::assertNotNull($token2);
        self::assertNotSame($token1, $token2);

        // Releasing with matching token unlocks immediately.
        $manager->release($id, $token2);
        self::assertNotNull($manager->acquire($schedule, $t0->modify('+11 minutes 5 seconds'), 600));

        // Invalid schedule ID returns null safely.
        self::assertNull($manager->acquire(['id' => 0], $t0));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function paidOrder(array $overrides = []): PaidDepositOrder
    {
        return PaidDepositOrder::fromArray(array_replace([
            'order_id' => 701,
            'customer_id' => 55,
            'user_id' => 12,
            'deposit_transaction_id' => 8801,
            'paid_at_gmt' => '2026-04-24 10:05:00',
        ], $overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function checkoutSnapshot(array $overrides = []): array
    {
        return array_replace_recursive([
            'version' => 1,
            'fingerprint' => 'base-fingerprint',
            'product_id' => 100,
            'variation_id' => 200,
            'original_quantity' => 1,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'collection_mode' => 'manual_only',
            'allow_early_payment' => false,
            'projection_mode' => 'manual_payment_link',
            'payment_method' => 'stripe',
            'gateway_supports_subscriptions' => false,
            'trial_days' => 144,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30',
            'due_timezone' => 'Europe/Warsaw',
            'late_purchase' => [
                'late' => false,
                'policy' => 'pay_full_now',
                'action' => 'allow_deposit',
            ],
            'disclosure' => [
                'field' => 'checkout_disclosure',
                'text' => 'Pay the deposit today and the balance later.',
                'requested_locale' => 'en_US',
                'source_locale' => 'en_US',
                'used_fallback' => false,
            ],
            'consent' => [
                'field' => 'consent_text',
                'text' => 'I authorise the scheduled balance collection.',
                'requested_locale' => 'en_US',
                'source_locale' => 'en_US',
                'used_fallback' => false,
                'version' => 3,
                'captured_at_gmt' => '2026-04-24 10:00:00',
            ],
        ], $overrides);
    }
}
