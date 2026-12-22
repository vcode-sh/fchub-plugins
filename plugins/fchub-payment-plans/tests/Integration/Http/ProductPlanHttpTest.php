<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Http;

use FChubPaymentPlans\Domain\Config\PlanConfigValidator;
use FChubPaymentPlans\Http\Controllers\ProductPlanController;
use FChubPaymentPlans\Http\Permissions\AdminRestPermission;
use FChubPaymentPlans\Http\Requests\ProductPlanConfigRequest;
use FChubPaymentPlans\Http\Responses\RestResponseFactory;
use FChubPaymentPlans\Http\RestRouteRegistrar;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Integration\Storage\FakeWpdb;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class ProductPlanHttpTest extends PluginTestCase
{
    private FakeWpdb $wpdb;

    private ProductPlanConfigRepository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $this->repository = new ProductPlanConfigRepository($this->wpdb);
    }

    public function testRegistersProductRoutesWithExpectedMethodsAndSchema(): void
    {
        $registrar = new RestRouteRegistrar($this->controller());

        $registrar->register();

        $route = $GLOBALS['_fchub_payment_plans_test_routes'][Constants::REST_NAMESPACE . '/products/(?P<product_id>\d+)'];
        self::assertSame(['GET', 'PUT'], array_column($route, 'methods'));
        self::assertSame('integer', $route[0]['args']['product_id']['type']);
        self::assertIsCallable($route[1]['schema']);

        $schema = ($route[1]['schema'])();
        self::assertArrayHasKey('collection_mode', $schema['properties']);
        self::assertSame(['fixed_date', 'days_after_purchase'], $schema['properties']['due_rule_type']['enum']);
        self::assertArrayNotHasKey('due_timezone', $schema['properties']);
        self::assertArrayNotHasKey('due_time', $schema['properties']);
        self::assertArrayHasKey('deposit_amount_major', $schema['properties']);
        self::assertArrayHasKey('fixed_balance_amount_major', $schema['properties']);
        self::assertArrayHasKey('allow_early_payment', $schema['properties']);
        self::assertArrayHasKey('payment_link_ttl_days', $schema['properties']);
        self::assertSame(1, $schema['properties']['deposit_percent']['minimum']);
        self::assertSame(99, $schema['properties']['deposit_percent']['maximum']);
    }

    public function testPermissionEnforcesManageOptionsAndValidAdminRestNonce(): void
    {
        $permission = new AdminRestPermission();

        // Valid admin + valid nonce -> allowed.
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = true;
        self::assertTrue($permission(new \WP_REST_Request(headers: ['X-WP-Nonce' => 'nonce-wp_rest'])));

        // Invalid nonce -> 403.
        $badNonce = $permission(new \WP_REST_Request(headers: ['X-WP-Nonce' => 'invalid']));
        self::assertInstanceOf(\WP_Error::class, $badNonce);
        self::assertSame('fchub_payment_plans_rest_nonce_required', $badNonce->get_error_code());
        self::assertSame(403, $badNonce->get_error_data()['status']);

        // Missing capability -> 403 even with valid nonce.
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;
        $forbidden = $permission(new \WP_REST_Request(headers: ['X-WP-Nonce' => 'nonce-wp_rest']));
        self::assertInstanceOf(\WP_Error::class, $forbidden);
        self::assertSame('fchub_payment_plans_forbidden', $forbidden->get_error_code());
        self::assertSame(403, $forbidden->get_error_data()['status']);
    }

    public function testShowReturnsPersistedConfigAndProductPriceGuardContext(): void
    {
        $this->wpdb->tables['wp_fct_product_details'][] = [
            'post_id' => 596,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
        ];
        $this->repository->save(596, [
            'enabled' => true,
            'plan_kind' => 'event',
            'due_rule_type' => 'fixed_date',
            'due_date' => '2026-09-15',
            'deposit_type' => 'fixed',
            'deposit_amount' => 50000,
            'balance_type' => 'remaining',
            'collection_mode' => 'manual_only',
        ]);

        $response = $this->controller()->show(new \WP_REST_Request(params: ['product_id' => 596]));

        self::assertSame(596, $response['data']['product_id']);
        self::assertTrue($response['data']['config']['enabled']);
        self::assertSame('event', $response['data']['config']['plan_kind']);
        self::assertSame('fixed_date', $response['data']['config']['due_rule_type']);
        self::assertSame('remaining', $response['data']['config']['balance_mode']);
        self::assertSame(596, $response['data']['product']['id']);
        self::assertSame(180000, $response['data']['product']['price']);
        self::assertSame('1,800.00 EUR', $response['data']['product']['price_label']);
        self::assertSame([], $response['data']['product']['variations']);
    }

    public function testVariableProductShowIncludesVariationsAndUpdateValidatesAgainstMaxPrice(): void
    {
        $this->wpdb->tables['wp_fct_product_details'][] = [
            'post_id' => 777,
            'min_price' => 10000,
            'max_price' => 50000,
            'variation_type' => 'simple_variations',
        ];
        $this->wpdb->tables['wp_fct_product_variations'] = [
            [
                'id' => 11,
                'post_id' => 777,
                'item_price' => 10000,
                'payment_type' => 'onetime',
                'item_status' => 'active',
                'variation_title' => 'Basic',
            ],
            [
                'id' => 12,
                'post_id' => 777,
                'item_price' => 50000,
                'payment_type' => 'onetime',
                'item_status' => 'active',
                'variation_title' => 'VIP',
            ],
        ];
        $controller = $this->controller();

        $show = $controller->show(new \WP_REST_Request(params: ['product_id' => 777]));
        self::assertCount(2, $show['data']['product']['variations']);
        self::assertSame(
            ['id' => 11, 'title' => 'Basic', 'price' => 10000, 'payment_type' => 'onetime'],
            $show['data']['product']['variations'][0],
        );

        // €150 deposit exceeds Basic (€100) but is valid for VIP (€500), so saving succeeds.
        $ok = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 777,
            'config' => [
                'enabled' => true,
                'plan_label' => 'VIP deposit',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'fixed',
                'deposit_amount_major' => '150.00',
                'balance_mode' => 'remaining',
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));
        self::assertIsArray($ok);
        self::assertSame(15000, $this->repository->load(777)['deposit_amount']);

        // €500 deposit equals max_price (€500), leaving zero balance on every variation -> rejected.
        $rejected = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 777,
            'config' => [
                'enabled' => true,
                'plan_label' => 'Too big deposit',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'fixed',
                'deposit_amount_major' => '500.00',
                'balance_mode' => 'remaining',
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));
        self::assertInstanceOf(\WP_Error::class, $rejected);
        self::assertSame(422, $rejected->get_error_data()['status']);
        self::assertArrayHasKey('deposit_amount', $rejected->get_error_data()['fields']);
    }

    public function testUpdatePersistsMajorUnitAliasesAndRejectsMoreThanTwoDecimals(): void
    {
        $controller = $this->controller();

        $saved = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 456,
            'config' => [
                'enabled' => true,
                'plan_label' => 'Money aliases',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'fixed',
                'deposit_amount_major' => '199.95',
                'balance_mode' => 'fixed',
                'fixed_balance_amount_major' => '1 234,50',
                'collection_mode' => 'manual_only',
                'allow_early_payment' => false,
                'payment_link_ttl_days' => 45,
                'checkout_disclosure' => 'Pay the deposit today and the balance on the due date.',
            ],
        ]));

        self::assertIsArray($saved);
        $persisted = $this->repository->load(456);
        self::assertSame(19995, $persisted['deposit_amount']);
        self::assertSame(123450, $persisted['balance_amount']);
        self::assertSame(19995, $saved['data']['config']['deposit_amount']);
        self::assertSame(123450, $saved['data']['config']['fixed_balance_amount']);
        self::assertFalse($saved['data']['config']['allow_early_payment']);
        self::assertSame(45, $saved['data']['config']['payment_link_ttl_days']);

        $badDecimals = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 456,
            'config' => [
                'enabled' => true,
                'plan_label' => 'Bad decimals',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'fixed',
                'deposit_amount_major' => '345.444',
                'balance_mode' => 'fixed',
                'fixed_balance_amount_major' => '12.345',
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));

        self::assertInstanceOf(\WP_Error::class, $badDecimals);
        self::assertSame('fchub_payment_plans_validation_failed', $badDecimals->get_error_code());
        self::assertArrayHasKey('deposit_amount', $badDecimals->get_error_data()['fields']);
        self::assertArrayHasKey('fixed_balance_amount', $badDecimals->get_error_data()['fields']);
    }

    public function testUpdateRejectsDepositAboveSimpleProductPrice(): void
    {
        $this->wpdb->tables['wp_fct_product_details'][] = [
            'post_id' => 456,
            'min_price' => 180000,
            'max_price' => 180000,
            'variation_type' => 'simple',
        ];

        $response = $this->controller()->update(new \WP_REST_Request(params: [
            'product_id' => 456,
            'config' => [
                'enabled' => true,
                'plan_label' => 'Deposit guard',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'fixed',
                'deposit_amount_major' => '1800.01',
                'balance_mode' => 'remaining',
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));

        self::assertInstanceOf(\WP_Error::class, $response);
        self::assertSame('fchub_payment_plans_validation_failed', $response->get_error_code());
        self::assertArrayHasKey('deposit_amount', $response->get_error_data()['fields']);
    }

    public function testUpdateDefaultsPercentDepositTo50AndRejects100Percent(): void
    {
        $controller = $this->controller();

        $defaulted = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 456,
            'config' => [
                'enabled' => true,
                'plan_label' => 'Percent deposit',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'percent',
                'balance_mode' => 'remaining',
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));
        self::assertIsArray($defaulted);
        self::assertSame(50, $this->repository->load(456)['deposit_percent']);
        self::assertSame(50, $defaulted['data']['config']['deposit_percent']);

        $hundredPercent = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 456,
            'config' => [
                'enabled' => true,
                'plan_label' => 'Full deposit',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15',
                'deposit_type' => 'percent',
                'deposit_percent' => 100,
                'balance_mode' => 'remaining',
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));
        self::assertInstanceOf(\WP_Error::class, $hundredPercent);
        self::assertSame('fchub_payment_plans_validation_failed', $hundredPercent->get_error_code());
        self::assertArrayHasKey('deposit_percent', $hundredPercent->get_error_data()['fields']);
    }

    public function testUpdateFillsRecommendedCopyNormalizesLegacyFieldsAndMapsDomainErrors(): void
    {
        $controller = $this->controller();

        // Blank copy gets recommended defaults for prefer_auto mode and persists into locale map.
        $autoSaved = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 123,
            'config' => [
                'enabled' => true,
                'plan_kind' => 'event',
                'plan_label' => 'Workshop deposit',
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => '2026-09-15 10:00',
                'due_date' => '',
                'due_time' => '09:00',
                'due_timezone' => 'America/New_York',
                'timezone' => 'UTC',
                'event_start_at_local' => '2026-10-01 09:00',
                'event_timezone' => 'America/New_York',
                'deposit_type' => 'fixed',
                'deposit_amount' => 20000,
                'balance_mode' => 'remaining',
                'balance_type' => 'fixed',
                'balance_amount' => 99999,
                'collection_mode' => 'prefer_auto',
                'checkout_disclosure' => '',
                'customer_consent_text' => '',
            ],
        ]));

        self::assertIsArray($autoSaved);
        $persisted = $this->repository->load(123);
        self::assertSame('2026-09-15', $persisted['due_date']);
        self::assertSame('', $persisted['due_time']);
        self::assertSame('Europe/Warsaw', $persisted['timezone']);
        self::assertSame('', $persisted['event']['start_date']);
        self::assertSame('Europe/Warsaw', $persisted['event']['timezone']);
        self::assertSame('remaining', $persisted['balance_type']);
        self::assertSame('2026-09-15', $autoSaved['data']['config']['due_rule_value']);
        self::assertSame('Europe/Warsaw', $autoSaved['data']['config']['due_timezone']);
        self::assertArrayNotHasKey('event_timezone', $autoSaved['data']['config']);
        self::assertStringContainsString('deposit today', $persisted['checkout_disclosure']);
        self::assertStringContainsString('collected automatically', $persisted['consent_text']);
        self::assertSame($persisted['checkout_disclosure'], $persisted['texts']['checkout_disclosure']['en_US']);
        self::assertSame($persisted['consent_text'], $persisted['texts']['consent_text']['en_US']);

        // Domain validator errors map back to simple editor field keys.
        $invalidDate = $controller->update(new \WP_REST_Request(params: [
            'product_id' => 123,
            'config' => [
                'enabled' => true,
                'due_rule_type' => 'fixed_date',
                'due_rule_value' => 'not-a-date',
                'deposit_type' => 'fixed',
                'deposit_amount' => 0,
                'collection_mode' => 'manual_only',
                'checkout_disclosure' => 'Pay deposit today.',
            ],
        ]));

        self::assertInstanceOf(\WP_Error::class, $invalidDate);
        self::assertSame('fchub_payment_plans_validation_failed', $invalidDate->get_error_code());
        self::assertSame(422, $invalidDate->get_error_data()['status']);
        self::assertArrayHasKey('due_rule_value', $invalidDate->get_error_data()['fields']);
        self::assertArrayHasKey('deposit_amount', $invalidDate->get_error_data()['fields']);
    }

    public function testEmptyReminderStringNormalizesToEmptyArrayIgnoresInactiveMoneyFieldsAndPreservesConsentNewlines(): void
    {
        $request = new ProductPlanConfigRequest();
        $result = $request->normalize([
            'enabled' => true,
            'due_rule_type' => 'fixed_date',
            'due_rule_value' => '2026-09-15',
            'deposit_type' => 'percent',
            'deposit_percent' => 30,
            'deposit_amount_major' => '12.345',
            'balance_mode' => 'remaining',
            'fixed_balance_amount_major' => '99.999',
            'collection_mode' => 'prefer_auto',
            'reminder_days' => '',
            'overdue_days' => '',
            'retry_days' => '0, -2, 3, 1',
            'customer_consent_text' => "Line one.\nLine two.",
            'checkout_disclosure' => 'Pay deposit today.',
        ]);

        self::assertSame([], $result['fields']);
        self::assertSame([], $result['config']['reminder_days_before']);
        self::assertSame([], $result['config']['reminder_days']);
        self::assertSame([], $result['config']['overdue_days_after']);
        self::assertSame([1, 3], $result['config']['retry_days_after_failure']);
        self::assertSame("Line one.\nLine two.", $result['config']['consent_text']);
        self::assertSame("Line one.\nLine two.", $result['config']['customer_consent_text']);
    }

    private function controller(): ProductPlanController
    {
        return new ProductPlanController(
            $this->repository,
            new PlanConfigValidator(),
            new ProductPlanConfigRequest(),
            new RestResponseFactory(),
        );
    }
}
