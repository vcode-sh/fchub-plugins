<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Balance;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\FluentCart\CustomerPortalEndpoint;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;
use FluentCart\Api\FluentCartGeneralApi;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Product;

final class CustomerPortalEndpointTest extends PluginTestCase
{
    private FakeWpdb $wpdb;

    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['_fchub_payment_plans_test_current_user_id'] = 401;
        CustomerResource::$currentCustomer = (object) ['id' => 301, 'user_id' => 401];
        $this->clock = new Clock(new DateTimeImmutable('2026-09-15 08:00:00', new DateTimeZone('UTC')));
    }

    public function testRegistersPaymentPlansTabWithSvgIcon(): void
    {
        $endpoint = new CustomerPortalEndpoint(new ScheduleRepository($this->wpdb), clock: $this->clock);

        $endpoint->register();

        self::assertArrayHasKey('payment-plans', FluentCartGeneralApi::$customerDashboardEndpoints);
        self::assertStringContainsString('<svg', FluentCartGeneralApi::$customerDashboardEndpoints['payment-plans']['icon_svg']);
        self::assertIsCallable(FluentCartGeneralApi::$customerDashboardEndpoints['payment-plans']['render_callback']);
    }

    public function testUnauthenticatedVisitorSeesSignInPromptAndNeverSeesCustomerSchedules(): void
    {
        $schedules = new ScheduleRepository($this->wpdb);
        $schedules->insert([
            'uuid' => 'private-schedule',
            'status' => ScheduleStatus::ManualRequired->value,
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
        ]);

        $GLOBALS['_fchub_payment_plans_test_current_user_id'] = 0;
        CustomerResource::$currentCustomer = null;

        ob_start();
        (new CustomerPortalEndpoint($schedules, clock: $this->clock))->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('Sign in to view payment plans', $html);
        self::assertStringNotContainsString('250.00 EUR', $html);
        self::assertStringNotContainsString('fluent-cart=custom_checkout', $html);
    }

    public function testAuthenticatedCustomerWithNoOwnSchedulesSeesEmptyStateWithoutLeakingOtherCustomers(): void
    {
        $schedules = new ScheduleRepository($this->wpdb);
        $schedules->insert([
            'uuid' => 'other-customer-schedule',
            'status' => ScheduleStatus::ManualRequired->value,
            'customer_id' => 999,
            'user_id' => 888,
            'deposit_order_id' => 555,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 99000,
            'deposit_amount' => 40000,
            'balance_amount' => 59000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
        ]);

        ob_start();
        (new CustomerPortalEndpoint($schedules, clock: $this->clock))->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('No payment plans yet', $html);
        self::assertStringNotContainsString('590.00 EUR', $html);
    }

    public function testRendersPayableScheduleWithPaymentLinkAndHidesActionBeforePayableWindow(): void
    {
        $schedules = new ScheduleRepository($this->wpdb);

        $payableOrder = new Order([
            'id' => 950,
            'uuid' => 'balance-order-950',
            'invoice_no' => 'INV-950',
            'type' => 'payment',
            'payment_status' => 'pending',
            'total_amount' => 25000,
            'total_paid' => 0,
        ]);
        $payableScheduleId = $schedules->insert([
            'uuid' => 'portal-payable',
            'status' => ScheduleStatus::ManualRequired->value,
            'customer_id' => 301,
            'user_id' => null,
            'deposit_order_id' => 991,
            'balance_order_id' => $payableOrder->id,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-15 07:30:00',
            'due_at_local' => '2026-09-15 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'created_at_gmt' => '2026-09-01 07:30:00',
            'collection_engine' => 'native_payment_link',
        ]);
        $payableOrder->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $payableScheduleId);
        $payableOrder->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        ob_start();
        (new CustomerPortalEndpoint($schedules, clock: $this->clock))->render();
        $payableHtml = (string) ob_get_clean();

        self::assertStringContainsString('Ready to pay', $payableHtml);
        self::assertStringContainsString('250.00 EUR', $payableHtml);
        self::assertStringContainsString('Pay now', $payableHtml);
        self::assertStringContainsString('fluent-cart=custom_checkout', $payableHtml);
        self::assertStringContainsString(rawurlencode($payableOrder->uuid), $payableHtml);

        // Now test a future pre-created balance order in isolation: must not show a payment link yet.
        $futureWpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $futureWpdb;
        $futureSchedules = new ScheduleRepository($futureWpdb);
        $futureBalance = new Order([
            'id' => 951,
            'uuid' => 'balance-order-951',
            'invoice_no' => 'INV-951',
            'type' => 'payment',
            'payment_status' => 'pending',
            'total_amount' => 25000,
            'total_paid' => 0,
        ]);
        $futureScheduleId = $futureSchedules->insert([
            'uuid' => 'portal-future-schedule',
            'status' => ScheduleStatus::Pending->value,
            'customer_id' => 301,
            'user_id' => 401,
            'deposit_order_id' => 995,
            'balance_order_id' => $futureBalance->id,
            'product_id' => 100,
            'variation_id' => 200,
            'currency' => 'EUR',
            'product_total' => 45000,
            'deposit_amount' => 20000,
            'balance_amount' => 25000,
            'due_at_gmt' => '2026-09-16 07:30:00',
            'due_at_local' => '2026-09-16 09:30:00',
            'due_timezone' => 'Europe/Warsaw',
            'collection_engine' => 'native_payment_link',
            'config' => [
                'balance_order' => [
                    'payable_from_gmt' => '2026-09-16 07:30:00',
                    'expires_at_gmt' => '2026-10-16 07:30:00',
                    'precreated_at_gmt' => '2026-09-15 07:30:00',
                ],
            ],
        ]);
        $futureBalance->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $futureScheduleId);
        $futureBalance->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);

        ob_start();
        (new CustomerPortalEndpoint($futureSchedules, clock: $this->clock))->render();
        $futureHtml = (string) ob_get_clean();

        self::assertStringContainsString('Remaining balance scheduled', $futureHtml);
        self::assertStringContainsString('Available on Sep 16, 2026', $futureHtml);
        self::assertStringContainsString('#INV-951', $futureHtml);
        self::assertStringNotContainsString('fluent-cart=custom_checkout', $futureHtml);
        self::assertStringNotContainsString('Pay now', $futureHtml);
    }

    public function testRecoversProjectedPlanOrdersWhenScheduleRowWasNeverCreated(): void
    {
        Product::seed(100);
        (new ProductPlanConfigRepository($this->wpdb))->save(100, [
            'enabled' => true,
            'plan_kind' => 'deposit',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-09-15',
            'due_time' => '09:30',
            'timezone' => 'Europe/Warsaw',
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'remaining',
            'collection_mode' => 'manual_only',
        ]);
        $this->wpdb->tables['wp_fct_product_variations'][] = [
            'id' => 200,
            'post_id' => 100,
            'item_status' => 'active',
            'item_price' => 45000,
        ];
        new Customer(['id' => 301, 'user_id' => 401, 'email' => 'buyer@example.test']);
        new Order([
            'id' => 991,
            'customer_id' => 301,
            'user_id' => 401,
            'uuid' => 'order-991',
            'invoice_no' => 'INV-991',
            'currency' => 'EUR',
            'payment_method' => 'offline_payment',
            'payment_method_title' => 'Cash',
            'total_amount' => 20000,
            'order_items' => [
                (object) [
                    'post_id' => 100,
                    'object_id' => 200,
                    'quantity' => 1,
                    'post_title' => 'Workshop',
                    'title' => 'Workshop',
                    'line_total' => 20000,
                    'other_info' => ['fchub_payment_plan_projected' => 'yes'],
                    'line_meta' => [],
                ],
            ],
        ]);

        ob_start();
        (new CustomerPortalEndpoint(
            new ScheduleRepository($this->wpdb),
            productPlans: new ProductPlanConfigRepository($this->wpdb),
            clock: new Clock(new DateTimeImmutable('2026-05-10 08:00:00', new DateTimeZone('UTC'))),
        ))->render();
        $html = (string) ob_get_clean();

        self::assertStringContainsString('#INV-991', $html);
        self::assertStringContainsString('Workshop', $html);
        self::assertStringContainsString('250.00 EUR', $html);
        self::assertStringContainsString('Sep 15, 2026', $html);
        self::assertStringContainsString('Paid via Cash', $html);
    }
}
