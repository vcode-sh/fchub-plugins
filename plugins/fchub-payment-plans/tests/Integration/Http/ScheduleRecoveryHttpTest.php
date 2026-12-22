<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Http;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityMatrix;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityResolver;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\Config\PlanConfigValidator;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleDiagnostics;
use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Http\Controllers\DiagnosticsController;
use FChubPaymentPlans\Http\Controllers\ProductPlanController;
use FChubPaymentPlans\Http\Controllers\ScheduleController;
use FChubPaymentPlans\Http\Requests\ProductPlanConfigRequest;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Http\RestRouteRegistrar;
use FChubPaymentPlans\Storage\AttemptRepository;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Hooks;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;

final class ScheduleRecoveryHttpTest extends PluginTestCase
{
    private FakeWpdb $wpdb;
    private ScheduleRepository $schedules;
    private EventRepository $events;
    private ScheduleController $scheduleController;
    private DiagnosticsController $diagnosticsController;
    private ScheduleRecoveryService $recovery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['_fchub_payment_plans_test_current_user_id'] = 777;
        $this->schedules = new ScheduleRepository($this->wpdb);
        $attempts = new AttemptRepository($this->wpdb);
        $this->events = new EventRepository($this->wpdb);
        $policy = new BalanceOrderSchedulePolicy();
        $links = new BalanceOrderLinkService($this->schedules, $policy);
        $orders = new NativeBalanceOrderFactory($this->schedules, $attempts, $this->events, links: $links, policy: $policy);
        $this->recovery = new ScheduleRecoveryService($this->schedules, $this->events, new RetryPlanner(), $orders, $links, $policy);
        $this->scheduleController = new ScheduleController($this->schedules, $this->recovery);
        $this->diagnosticsController = new DiagnosticsController(
            $this->schedules,
            new ScheduleDiagnostics($this->events),
            new GatewayCapabilityMatrix(new GatewayCapabilityResolver(), $this->schedules),
        );
    }

    public function testRegistersScheduleRecoveryRoutesBehindAdminPermissionAndNonce(): void
    {
        (new RestRouteRegistrar($this->productController(), $this->scheduleController, $this->diagnosticsController))->register();

        $routes = $GLOBALS['_fchub_payment_plans_test_routes'];
        self::assertArrayHasKey(Constants::REST_NAMESPACE . '/schedules', $routes);
        self::assertArrayHasKey(Constants::REST_NAMESPACE . '/diagnostics/gateways', $routes);
        self::assertArrayHasKey(Constants::REST_NAMESPACE . '/schedules/(?P<uuid>[A-Za-z0-9_-]+)/retry', $routes);
        self::assertArrayHasKey(Constants::REST_NAMESPACE . '/schedules/(?P<uuid>[A-Za-z0-9_-]+)/diagnostics', $routes);

        $permission = $routes[Constants::REST_NAMESPACE . '/schedules/(?P<uuid>[A-Za-z0-9_-]+)/retry'][0]['permission_callback'];

        // Missing/invalid nonce rejected with 403.
        $badNonce = $permission(new \WP_REST_Request(headers: ['X-WP-Nonce' => 'invalid']));
        self::assertInstanceOf(\WP_Error::class, $badNonce);
        self::assertSame(403, $badNonce->get_error_data()['status']);

        // Missing manage_options capability rejected with 403.
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;
        $forbidden = $permission(new \WP_REST_Request(headers: ['X-WP-Nonce' => 'nonce-wp_rest']));
        self::assertInstanceOf(\WP_Error::class, $forbidden);
        self::assertSame('fchub_payment_plans_forbidden', $forbidden->get_error_code());
    }

    public function testRecoveryActionsUpdateSchedulesRejectTerminalAndUnknownSchedulesAndRedactLockToken(): void
    {
        $retryId = $this->createSchedule([
            'uuid' => 'schedule-retry',
            'status' => ScheduleStatus::Failed->value,
            'due_at_gmt' => '2099-09-15 07:30:00',
            'lock_token' => 'secret-lock-token-xyz',
        ]);

        // Show redacts lock_token and returns 404 for unknown UUID.
        $shown = $this->scheduleController->show(new \WP_REST_Request(params: ['uuid' => 'schedule-retry']));
        self::assertSame('[redacted]', $shown['data']['schedule']['lock_token']);

        $notFound = $this->scheduleController->show(new \WP_REST_Request(params: ['uuid' => 'missing-uuid']));
        self::assertInstanceOf(\WP_Error::class, $notFound);
        self::assertSame(404, $notFound->get_error_data()['status']);

        $diagNotFound = $this->diagnosticsController->show(new \WP_REST_Request(params: ['uuid' => 'missing-uuid']));
        self::assertInstanceOf(\WP_Error::class, $diagNotFound);
        self::assertSame(404, $diagNotFound->get_error_data()['status']);

        // Retry transitions Failed -> RetryScheduled.
        $retry = $this->scheduleController->retry(new \WP_REST_Request(params: ['uuid' => 'schedule-retry']));
        self::assertSame(ScheduleStatus::RetryScheduled->value, $retry['data']['schedule']['status']);
        self::assertSame('admin_retry_scheduled', $this->events->listForSchedule($retryId)[0]['event_type']);

        // Reschedule moves due date and returns to Pending.
        $reschedule = $this->scheduleController->reschedule(new \WP_REST_Request(params: [
            'uuid' => 'schedule-retry',
            'due_at_gmt' => '2026-10-01 10:00:00',
            'due_timezone' => 'Europe/Warsaw',
        ]));
        self::assertSame(ScheduleStatus::Pending->value, $reschedule['data']['schedule']['status']);
        self::assertSame('2026-10-01 10:00:00', $this->schedules->find($retryId)['due_at_gmt']);

        // MarkPaid transitions to terminal Paid, after which cancel/retry/reschedule/paymentLink are rejected.
        $paidId = $this->createSchedule(['uuid' => 'schedule-paid', 'deposit_order_id' => 992]);
        $paid = $this->scheduleController->markPaid(new \WP_REST_Request(params: ['uuid' => 'schedule-paid']));
        self::assertSame(ScheduleStatus::Paid->value, $paid['data']['schedule']['status']);
        self::assertSame('admin_marked_paid', $this->events->listForSchedule($paidId)[0]['event_type']);

        foreach (['cancel', 'retry', 'markPaid'] as $action) {
            $blocked = $this->scheduleController->{$action}(new \WP_REST_Request(params: ['uuid' => 'schedule-paid']));
            self::assertInstanceOf(\WP_Error::class, $blocked, "Expected {$action} on paid schedule to fail.");
            self::assertSame('fchub_payment_plans_invalid_schedule_action', $blocked->get_error_code());
        }
    }

    public function testPaymentLinkEndpointReturnsALinkThatWorksSignedOut(): void
    {
        $this->createSchedule([
            'uuid' => 'sched-guest-link',
            'deposit_order_id' => 7101,
            'due_at_gmt' => '2099-09-15 07:30:00',
            'user_id' => null,
        ]);
        $this->createSchedule([
            'uuid' => 'sched-user-link',
            'deposit_order_id' => 7102,
            'due_at_gmt' => '2099-09-15 07:30:00',
            'user_id' => 401,
        ]);

        $guestResponse = $this->scheduleController->paymentLink(new \WP_REST_Request(params: ['uuid' => 'sched-guest-link']));
        self::assertIsArray($guestResponse);
        self::assertStringContainsString('fluent-cart=custom_checkout', $guestResponse['data']['payment_link']);
        self::assertStringContainsString(Constants::BALANCE_GUEST_TOKEN_QUERY_ARG . '=', $guestResponse['data']['payment_link']);

        $userResponse = $this->scheduleController->paymentLink(new \WP_REST_Request(params: ['uuid' => 'sched-user-link']));
        self::assertIsArray($userResponse);
        self::assertStringContainsString('fluent-cart=custom_checkout', $userResponse['data']['payment_link']);
        self::assertStringContainsString(Constants::BALANCE_GUEST_TOKEN_QUERY_ARG . '=', $userResponse['data']['payment_link']);
    }

    public function testDiagnosticsRedactsSecretsAndEventXss(): void
    {
        $id = $this->createSchedule(['uuid' => 'schedule-diagnostics', 'status' => ScheduleStatus::Failed->value]);
        $this->events->record($id, 'gateway_failed', '<script>alert(1)</script>Gateway failed.', [
            'token' => 'super-secret-token',
            'gateway_payload' => ['card' => '4242424242424242'],
            'safe_note' => '<b>retry this</b>',
        ], 'warning');

        $response = $this->diagnosticsController->show(new \WP_REST_Request(params: ['uuid' => 'schedule-diagnostics']));
        $json = wp_json_encode($response);

        self::assertIsString($json);
        self::assertStringContainsString('next_action', $json);
        self::assertStringNotContainsString('<script', $json);
        self::assertStringNotContainsString('super-secret-token', $json);
        self::assertStringNotContainsString('4242424242424242', $json);
        self::assertSame('[redacted]', $response['data']['diagnostics']['recent_events'][0]['context']['token']);
        self::assertSame('retry this', $response['data']['diagnostics']['recent_events'][0]['context']['safe_note']);
    }

    public function testBackfillCreatesMissingNativeBalanceOrdersIdempotentlyAndSkipsTerminalSchedules(): void
    {
        $openId = $this->createSchedule([
            'uuid' => 'schedule-backfill',
            'deposit_order_id' => 1991,
            'user_id' => null,
            'balance_order_id' => null,
            'config' => [
                'checkout_snapshot' => [
                    'fingerprint' => 'http-backfill',
                    'product_id' => 100,
                    'variation_id' => 200,
                    'currency' => 'EUR',
                    'deposit_amount' => 20000,
                    'balance_amount' => 25000,
                    'collection_mode' => 'manual_only',
                    'projection_mode' => 'manual_payment_link',
                    'product_profile' => [
                        'allow_early_payment' => false,
                        'payment_link_ttl_days' => 30,
                    ],
                ],
            ],
        ]);
        $this->createSchedule([
            'uuid' => 'schedule-backfill-paid',
            'deposit_order_id' => 1992,
            'status' => ScheduleStatus::Paid->value,
            'balance_order_id' => null,
        ]);

        $first = $this->recovery->backfillNativeBalanceOrders();
        $second = $this->recovery->backfillNativeBalanceOrders();
        $schedule = $this->schedules->find($openId);

        self::assertSame(1, $first['processed']);
        self::assertSame(1, $first['created']);
        self::assertSame(0, $second['processed']);
        self::assertGreaterThan(0, (int) $schedule['balance_order_id']);
        self::assertSame('2026-09-15 07:30:00', $schedule['config']['balance_order']['payable_from_gmt']);
        self::assertNotEmpty($schedule['config']['balance_order']['guest_token_hash']);
    }

    public function testRescheduleRecalculatesPayableExpiryWindowsSyncsSubscriptionAndReschedulesJobs(): void
    {
        $id = $this->createSchedule([
            'uuid' => 'schedule-reschedule-window',
            'deposit_order_id' => 2991,
            'created_at_gmt' => '2026-04-24 10:00:00',
            'expires_at_gmt' => '2026-10-15 07:30:00',
            'config' => [
                'checkout_snapshot' => [
                    'product_profile' => [
                        'allow_early_payment' => false,
                        'payment_link_ttl_days' => 30,
                    ],
                ],
                'balance_order' => [
                    'payable_from_gmt' => '2026-09-15 07:30:00',
                    'expires_at_gmt' => '2026-10-15 07:30:00',
                ],
            ],
        ]);

        $updated = $this->recovery->reschedule(
            'schedule-reschedule-window',
            '2026-11-01 10:00:00',
            '2026-11-01 11:00:00',
            'Europe/Warsaw',
            777,
        );

        self::assertSame('2026-11-01 10:00:00', $updated['config']['balance_order']['payable_from_gmt']);
        self::assertSame('2026-12-01 10:00:00', $updated['expires_at_gmt']);
        self::assertNotFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'schedule-reschedule-window'],
            Constants::ACTION_GROUP,
        ));

        $retried = $this->recovery->retry(
            'schedule-reschedule-window',
            new DateTimeImmutable('2026-11-02 10:00:00', new DateTimeZone('UTC')),
            777,
        );
        self::assertSame($id, (int) $retried['id']);
        self::assertNotFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_RETRY,
            ['schedule_uuid' => 'schedule-reschedule-window'],
            Constants::ACTION_GROUP,
        ));

        // Local date + timezone conversion to GMT on a manual schedule.
        $this->createSchedule([
            'uuid' => 'schedule-tz-reschedule',
            'status' => ScheduleStatus::Pending->value,
            'deposit_order_id' => 6001,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);

        $response = $this->scheduleController->reschedule(new \WP_REST_Request(params: [
            'uuid' => 'schedule-tz-reschedule',
            'due_date' => '2026-10-10',
            'due_timezone' => 'Europe/Warsaw',
        ]));
        self::assertSame('2026-10-10 07:30:00', $response['data']['schedule']['due_at_gmt']);
        self::assertSame('2026-10-10 09:30:00', $response['data']['schedule']['due_at_local']);
        self::assertSame(ScheduleStatus::Pending->value, $response['data']['schedule']['status']);

        // Active auto_scheduled gateway-managed subscriptions cannot be rescheduled remotely.
        $sub = new Subscription(['id' => 701, 'status' => 'active', 'next_billing_date' => '2026-09-15 07:30:00']);
        $autoId = $this->createSchedule([
            'uuid' => 'schedule-auto-reschedule',
            'status' => ScheduleStatus::AutoScheduled->value,
            'collection_engine' => 'fluentcart_subscription',
            'deposit_order_id' => 6009,
            'fluentcart_subscription_id' => 701,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);

        $rejected = $this->scheduleController->reschedule(new \WP_REST_Request(params: [
            'uuid' => 'schedule-auto-reschedule',
            'due_date' => '2026-10-10',
            'due_timezone' => 'Europe/Warsaw',
        ]));
        self::assertInstanceOf(\WP_Error::class, $rejected);
        self::assertSame('fchub_payment_plans_invalid_schedule_action', $rejected->get_error_code());
        self::assertStringContainsString('manual collection', strtolower($rejected->get_error_message()));
        self::assertSame('2026-09-15 07:30:00', $this->schedules->find($autoId)['due_at_gmt']);
        self::assertSame('2026-09-15 07:30:00', $sub->next_billing_date);

        // Automatic subscription schedules in retry_scheduled/overdue/failed status must also be blocked from rescheduling.
        $retrySubId = $this->createSchedule([
            'uuid' => 'schedule-auto-retry-reschedule',
            'status' => ScheduleStatus::RetryScheduled->value,
            'collection_engine' => 'fluentcart_subscription',
            'deposit_order_id' => 6010,
            'fluentcart_subscription_id' => 701,
            'due_at_gmt' => '2026-09-15 07:30:00',
        ]);
        $rejectedRetry = $this->scheduleController->reschedule(new \WP_REST_Request(params: [
            'uuid' => 'schedule-auto-retry-reschedule',
            'due_date' => '2026-10-10',
            'due_timezone' => 'Europe/Warsaw',
        ]));
        self::assertInstanceOf(\WP_Error::class, $rejectedRetry);
        self::assertSame('2026-09-15 07:30:00', $this->schedules->find($retrySubId)['due_at_gmt']);
    }

    public function testIndexReturnsPaginationCountsMultiCurrencySummaryAndCustomerMetadata(): void
    {
        $this->wpdb->tables[$this->wpdb->prefix . 'fct_customers'][] = [
            'id' => 301,
            'email' => 'alice@example.com',
            'first_name' => 'Alice',
            'last_name' => 'Smith',
        ];
        $this->wpdb->tables[$this->wpdb->prefix . 'fct_customers'][] = [
            'id' => 302,
            'email' => 'bob@example.com',
            'first_name' => 'Bob',
            'last_name' => 'Jones',
        ];

        $this->createSchedule(['uuid' => 'sched-paid', 'status' => ScheduleStatus::Paid->value, 'customer_id' => 301, 'deposit_order_id' => 5001, 'currency' => 'EUR', 'balance_amount' => 10000, 'due_at_gmt' => '2026-06-01 09:00:00']);
        $this->createSchedule(['uuid' => 'sched-overdue', 'status' => ScheduleStatus::Overdue->value, 'customer_id' => 301, 'deposit_order_id' => 5002, 'currency' => 'EUR', 'balance_amount' => 25000, 'due_at_gmt' => '2026-07-01 09:00:00']);
        $this->createSchedule(['uuid' => 'sched-pending-usd', 'status' => ScheduleStatus::Pending->value, 'customer_id' => 302, 'deposit_order_id' => 5003, 'currency' => 'USD', 'balance_amount' => 30000, 'due_at_gmt' => '2026-08-01 09:00:00']);

        $response = $this->scheduleController->index(new \WP_REST_Request(params: ['page' => 1, 'per_page' => 2]));

        self::assertCount(2, $response['data']['schedules']);
        self::assertSame('sched-pending-usd', $response['data']['schedules'][0]['uuid']);
        self::assertSame('bob@example.com', $response['data']['schedules'][0]['customer_email']);
        self::assertSame('Bob Jones', $response['data']['schedules'][0]['customer_name']);
        self::assertSame(['page' => 1, 'per_page' => 2, 'total' => 3, 'total_pages' => 2], $response['data']['pagination']);
        self::assertSame(['all' => 3, 'attention' => 1, 'active' => 2, 'paid' => 1, 'closed' => 0], $response['data']['counts']);
        self::assertSame(['EUR' => 25000, 'USD' => 30000], $response['data']['summary']['outstanding_by_currency']);

        $search = $this->scheduleController->index(new \WP_REST_Request(params: ['status' => 'attention', 'search' => 'alice@example.com']));
        self::assertCount(1, $search['data']['schedules']);
        self::assertSame('sched-overdue', $search['data']['schedules'][0]['uuid']);
    }

    public function testCancelAndMarkPaidCleanUpUnpaidBalanceOrderAndLinkedSubscription(): void
    {
        $balanceOrder = new Order([
            'id' => 7701,
            'status' => 'pending',
            'payment_status' => 'pending',
            'type' => 'payment',
            'total_amount' => 25000,
            'total_paid' => 0,
        ]);
        $subCancel = new Subscription(['id' => 702, 'status' => 'active']);
        $cancelId = $this->createSchedule([
            'uuid' => 'schedule-cancel-cleanup',
            'deposit_order_id' => 6002,
            'balance_order_id' => 7701,
            'fluentcart_subscription_id' => 702,
        ]);
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $cancelId);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, 'balance');

        $this->scheduleController->cancel(new \WP_REST_Request(params: ['uuid' => 'schedule-cancel-cleanup']));
        self::assertSame('canceled', $balanceOrder->status);
        self::assertSame('failed', $balanceOrder->payment_status);
        self::assertSame('canceled', $subCancel->status);

        $subPaid = new Subscription(['id' => 703, 'status' => 'active']);
        $this->createSchedule([
            'uuid' => 'schedule-mark-paid-cleanup',
            'deposit_order_id' => 6003,
            'fluentcart_subscription_id' => 703,
        ]);

        $this->scheduleController->markPaid(new \WP_REST_Request(params: ['uuid' => 'schedule-mark-paid-cleanup']));
        self::assertSame('canceled', $subPaid->status);
    }

    public function testCancelAndMarkPaidRefuseWhenRemoteSubscriptionCancellationFailsAndUnscheduleJobsOnSuccess(): void
    {
        $failingSub = new Subscription(['id' => 704, 'status' => 'active']);
        $failingSub->cancelRemoteError = new \WP_Error('gateway_error', 'Gateway timeout');

        $balanceOrder = new Order([
            'id' => 7704,
            'status' => 'pending',
            'payment_status' => 'pending',
            'type' => 'payment',
            'total_amount' => 25000,
            'total_paid' => 0,
        ]);
        $schedId = $this->createSchedule([
            'uuid' => 'schedule-cancel-fail',
            'deposit_order_id' => 6004,
            'balance_order_id' => 7704,
            'fluentcart_subscription_id' => 704,
            'status' => ScheduleStatus::AutoScheduled->value,
            'collection_engine' => 'fluentcart_subscription',
        ]);
        $balanceOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $schedId);
        $balanceOrder->updateMeta(Constants::ORDER_META_ROLE, 'balance');

        $cancelErr = $this->scheduleController->cancel(new \WP_REST_Request(params: ['uuid' => 'schedule-cancel-fail']));
        self::assertInstanceOf(\WP_Error::class, $cancelErr);
        self::assertSame(ScheduleStatus::AutoScheduled->value, $this->schedules->find($schedId)['status']);
        self::assertSame('pending', $balanceOrder->status);

        $paidErr = $this->scheduleController->markPaid(new \WP_REST_Request(params: ['uuid' => 'schedule-cancel-fail']));
        self::assertInstanceOf(\WP_Error::class, $paidErr);
        self::assertSame(ScheduleStatus::AutoScheduled->value, $this->schedules->find($schedId)['status']);
        self::assertSame('subscription_cancel_failed', $this->events->listForSchedule($schedId)[0]['event_type']);

        // When remote cancel succeeds, queued Action Scheduler jobs are unscheduled.
        $failingSub->cancelRemoteError = null;
        as_schedule_single_action(
            time() + 3600,
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'schedule-cancel-fail'],
            Constants::ACTION_GROUP,
        );
        self::assertNotFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'schedule-cancel-fail'],
            Constants::ACTION_GROUP,
        ));

        $ok = $this->scheduleController->cancel(new \WP_REST_Request(params: ['uuid' => 'schedule-cancel-fail']));
        self::assertIsArray($ok);
        self::assertSame(ScheduleStatus::Canceled->value, $ok['data']['schedule']['status']);
        self::assertFalse(as_has_scheduled_action(
            Constants::ACTION_PROCESS_DUE,
            ['schedule_uuid' => 'schedule-cancel-fail'],
            Constants::ACTION_GROUP,
        ));
    }

    public function testExpiredScheduleCanBeMarkedPaidCanceledOrGivenANewDueDateThatRevivesTheLink(): void
    {
        $expired = ['status' => ScheduleStatus::Expired->value, 'due_at_gmt' => '2020-01-01 09:00:00', 'expires_at_gmt' => '2020-01-31 09:00:00'];
        $request = static fn (string $uuid, array $params = []): \WP_REST_Request => new \WP_REST_Request(params: ['uuid' => $uuid] + $params);

        $this->createSchedule(['uuid' => 'expired-paid', 'deposit_order_id' => 8001] + $expired);
        $announced = [];
        add_action(Hooks::BALANCE_PAID, static function (array $schedule) use (&$announced): void {
            $announced[] = [(int) $schedule['deposit_order_id'], $schedule['status']];
        });
        $paid = $this->scheduleController->markPaid($request('expired-paid'));
        self::assertSame(ScheduleStatus::Paid->value, $paid['data']['schedule']['status']);
        self::assertSame([[8001, 'paid']], $announced, 'Other plugins learn that staff settled the plan.');

        $this->createSchedule(['uuid' => 'expired-canceled', 'deposit_order_id' => 8002] + $expired);
        $canceled = $this->scheduleController->cancel($request('expired-canceled'));
        self::assertSame(ScheduleStatus::Canceled->value, $canceled['data']['schedule']['status']);
        foreach (['expired-paid', 'expired-canceled'] as $final) {
            self::assertInstanceOf(\WP_Error::class, $this->scheduleController->reschedule($request($final, ['due_date' => '2099-01-01'])));
        }

        $id = $this->createSchedule(['uuid' => 'expired-moved', 'deposit_order_id' => 8003] + $expired);
        foreach (['paymentLink', 'retry'] as $action) {
            $refused = $this->scheduleController->{$action}($request('expired-moved'));
            self::assertInstanceOf(\WP_Error::class, $refused);
            self::assertStringContainsString('new due date', $refused->get_error_message());
        }
        self::assertSame(ScheduleStatus::Expired->value, $this->schedules->find($id)['status']);
        self::assertStringContainsString('new due date', (new ScheduleDiagnostics($this->events))->forSchedule($this->schedules->find($id))['next_action']);

        $moved = $this->scheduleController->reschedule($request('expired-moved', ['due_date' => '2099-01-01']));
        self::assertSame(ScheduleStatus::Pending->value, $moved['data']['schedule']['status']);
        self::assertStringStartsWith('2099-01-31', $moved['data']['schedule']['expires_at_gmt']);

        $link = $this->scheduleController->paymentLink($request('expired-moved'));
        self::assertStringContainsString('custom_checkout', $link['data']['payment_link']);
        $fresh = $this->schedules->find($id);
        (new NativeBalancePaymentLinkGuard($this->schedules))->guardCustomCheckout(Order::find((int) $fresh['balance_order_id']), ['user_id' => 401]);
    }

    public function testALinkPastItsExpiryIsNotHandedOutEvenBeforeAnybodyOpenedIt(): void
    {
        $this->createSchedule(['uuid' => 'overdue-dead-link', 'status' => ScheduleStatus::Overdue->value, 'due_at_gmt' => '2020-01-01 09:00:00']);

        $refused = $this->scheduleController->paymentLink(new \WP_REST_Request(params: ['uuid' => 'overdue-dead-link']));

        self::assertInstanceOf(\WP_Error::class, $refused);
        self::assertStringContainsString('expired', $refused->get_error_message());
    }

    public function testNewDueDateOnAnExpiredAutomaticScheduleStopsTheSubscriptionBeforeOpeningALink(): void
    {
        $subscription = new Subscription(['id' => 705, 'status' => 'active']);
        $subscription->cancelRemoteError = new \WP_Error('gateway_error', 'Gateway timeout');
        $id = $this->createSchedule([
            'uuid' => 'expired-auto',
            'status' => ScheduleStatus::Expired->value,
            'collection_engine' => 'fluentcart_subscription',
            'fluentcart_subscription_id' => 705,
            'due_at_gmt' => '2020-01-01 09:00:00',
        ]);
        $request = new \WP_REST_Request(params: ['uuid' => 'expired-auto', 'due_date' => '2099-01-01']);

        // While the card could still be charged, no second way to pay may appear.
        self::assertInstanceOf(\WP_Error::class, $this->scheduleController->reschedule($request));
        $unchanged = $this->schedules->find($id);
        self::assertSame(
            [ScheduleStatus::Expired->value, 'fluentcart_subscription', '2020-01-01 09:00:00'],
            [$unchanged['status'], $unchanged['collection_engine'], $unchanged['due_at_gmt']],
        );

        $subscription->cancelRemoteError = null;
        $moved = $this->scheduleController->reschedule($request);
        self::assertSame(ScheduleStatus::Pending->value, $moved['data']['schedule']['status']);
        self::assertSame('native_payment_link', $moved['data']['schedule']['collection_engine']);
        self::assertSame('canceled', $subscription->status);
        self::assertIsArray($this->scheduleController->paymentLink(new \WP_REST_Request(params: ['uuid' => 'expired-auto'])));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function createSchedule(array $overrides = []): int
    {
        return $this->schedules->insert(array_replace_recursive([
            'uuid' => 'schedule-http',
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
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
            'collection_mode' => 'manual_only',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'checkout_snapshot' => [
                    'retry_days_after_failure' => [1, 3, 7],
                ],
            ],
        ], $overrides));
    }

    private function productController(): ProductPlanController
    {
        return new ProductPlanController(
            new ProductPlanConfigRepository($this->wpdb),
            new PlanConfigValidator(),
            new ProductPlanConfigRequest(),
            new RestResponseFactory(),
        );
    }
}
