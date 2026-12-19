<?php

declare(strict_types=1);

namespace FChubFakturownia\Tests\Unit;

use FChubFakturownia\API\FakturowniaAPI;
use FChubFakturownia\Checkout\CheckoutFields;
use FChubFakturownia\Handler\InvoiceHandler;
use FChubFakturownia\Handler\RefundHandler;
use FChubFakturownia\Integration\FakturowniaIntegration;
use FChubFakturownia\Tests\PluginTestCase;

final class HardeningRegressionTest extends PluginTestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        parent::tearDown();
    }

    public function testIntegrationRunsGlobalFeedInBackground(): void
    {
        $integration = new FakturowniaIntegration();
        $prop = new \ReflectionProperty($integration, 'runOnBackgroundForGlobal');

        $this->assertTrue($prop->getValue($integration));
    }

    public function testApiRequestsUseFifteenSecondTimeout(): void
    {
        $timeouts = [];
        $this->mockApiHandler(function (string $method, string $url, array $args) use (&$timeouts) {
            $timeouts[] = $args['timeout'] ?? null;

            if (str_contains($url, '.pdf')) {
                return [
                    'response' => ['code' => 200],
                    'body'     => '%PDF-1.4 test',
                    'headers'  => ['content-type' => 'application/pdf'],
                ];
            }

            return [
                'response' => ['code' => 200],
                'body'     => json_encode(['id' => 1]),
                'headers'  => ['content-type' => 'application/json'],
            ];
        });

        $api = new FakturowniaAPI('testfirma', 'test-token');
        $api->getInvoice(1);
        $api->downloadInvoicePdf(1);

        $this->assertSame([15, 15], $timeouts);
    }

    public function testInvoiceHandlerUsesPerOrderMysqlLockAndRechecksMetaAfterAcquire(): void
    {
        $this->setSettings();
        $order = $this->createOrder(['id' => 77]);

        $queries = [];
        $GLOBALS['wpdb'] = new class ($order, $queries) {
            /** @var list<string> */
            public array $queries;

            public function __construct(
                private readonly object $order,
                array &$queries
            ) {
                $this->queries = &$queries;
            }

            public function prepare(string $query, ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), $args);
            }

            public function get_var(string $sql): string
            {
                $this->queries[] = $sql;
                if (str_contains($sql, 'GET_LOCK')) {
                    // Simulate a concurrent worker finishing invoice creation while we waited for the lock.
                    $this->order->updateMeta('_fakturownia_invoice_id', 999);
                    return '1';
                }

                return '1';
            }
        };

        $apiCalls = 0;
        $this->mockApiHandler(function () use (&$apiCalls) {
            $apiCalls++;
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 1000]), 'headers' => []];
        });

        $handler = new InvoiceHandler(new FakturowniaAPI('testfirma', 'test-token'));
        $result = $handler->createInvoice($order);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame(0, $apiCalls);
        $this->assertCount(2, $queries);
        $this->assertStringContainsString("GET_LOCK('fchub_fkt_inv_77'", $queries[0]);
        $this->assertStringContainsString("RELEASE_LOCK('fchub_fkt_inv_77')", $queries[1]);
    }

    public function testRefundHandlerUsesPerOrderMysqlLockAndRechecksMetaAfterAcquire(): void
    {
        $this->setSettings();
        $order = $this->createOrder([
            'id'   => 88,
            'meta' => ['_fakturownia_invoice_id' => 500],
        ]);

        $queries = [];
        $GLOBALS['wpdb'] = new class ($order, $queries) {
            /** @var list<string> */
            public array $queries;

            public function __construct(
                private readonly object $order,
                array &$queries
            ) {
                $this->queries = &$queries;
            }

            public function prepare(string $query, ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), $args);
            }

            public function get_var(string $sql): string
            {
                $this->queries[] = $sql;
                if (str_contains($sql, 'GET_LOCK')) {
                    // Simulate another worker creating the correction while we waited.
                    $this->order->updateMeta('_fakturownia_correction_id', 600);
                    return '1';
                }

                return '1';
            }
        };

        $apiCalls = 0;
        $this->mockApiHandler(function () use (&$apiCalls) {
            $apiCalls++;
            return ['response' => ['code' => 200], 'body' => json_encode(['id' => 601]), 'headers' => []];
        });

        $handler = new RefundHandler(new FakturowniaAPI('testfirma', 'test-token'));
        $result = $handler->createCorrectionInvoice($order);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame(0, $apiCalls);
        $this->assertCount(2, $queries);
        $this->assertStringContainsString("GET_LOCK('fchub_fkt_corr_88'", $queries[0]);
        $this->assertStringContainsString("RELEASE_LOCK('fchub_fkt_corr_88')", $queries[1]);
    }

    public function testKsefPollerRetriesTransientApiErrorsAndEmptyGovStatus(): void
    {
        $this->setSettings();

        // 1. Transient API error schedules retry and logs warning on first retry.
        $orderApiErr = $this->createOrder([
            'id'   => 91,
            'meta' => ['_fakturownia_invoice_id' => 301],
        ]);
        $GLOBALS['_fchub_test_orders'][91] = $orderApiErr;
        $this->mockApiResponse(['error' => 'Service unavailable'], 503);

        InvoiceHandler::pollKsefStatus(91, 301);

        $this->assertSame(1, $orderApiErr->getMeta('_fakturownia_ksef_retry_count'));
        $this->assertCount(1, $GLOBALS['_fchub_test_scheduled_events']);
        $this->assertSame('warning', $orderApiErr->getTestLogs()[0]['level']);

        // 2. Empty gov_status schedules retry instead of silently dropping polling.
        $GLOBALS['_fchub_test_scheduled_events'] = [];
        $orderEmpty = $this->createOrder([
            'id'   => 92,
            'meta' => ['_fakturownia_invoice_id' => 302],
        ]);
        $GLOBALS['_fchub_test_orders'][92] = $orderEmpty;
        $this->mockApiResponse(['id' => 302, 'gov_status' => null]);

        InvoiceHandler::pollKsefStatus(92, 302);

        $this->assertSame(1, $orderEmpty->getMeta('_fakturownia_ksef_retry_count'));
        $this->assertCount(1, $GLOBALS['_fchub_test_scheduled_events']);

        // 3. Respects retry cap of 30 on repeated API errors.
        $GLOBALS['_fchub_test_scheduled_events'] = [];
        $orderCapped = $this->createOrder([
            'id'   => 93,
            'meta' => [
                '_fakturownia_invoice_id'       => 303,
                '_fakturownia_ksef_retry_count' => 30,
            ],
        ]);
        $GLOBALS['_fchub_test_orders'][93] = $orderCapped;
        $this->mockApiResponse(['error' => 'Bad gateway'], 502);

        InvoiceHandler::pollKsefStatus(93, 303);

        $this->assertEmpty($GLOBALS['_fchub_test_scheduled_events']);
        $this->assertSame('warning', $orderCapped->getTestLogs()[0]['level']);
    }

    public function testCheckoutValidationAcceptsValidEuVatAndPrefixedPolishNip(): void
    {
        foreach (['DE123456789', 'NL123456789B01', 'FRAB123456789', 'PL5213017228', 'PL 521-301-72-28'] as $valid) {
            $result = CheckoutFields::validateCheckoutNip(null, ['data' => ['billing_nip' => $valid]]);
            $this->assertNull($result, "Expected valid tax ID to pass: {$valid}");
        }

        foreach (['DE123', 'PL1234567890', 'XX123456789'] as $invalid) {
            $result = CheckoutFields::validateCheckoutNip(null, ['data' => ['billing_nip' => $invalid]]);
            $this->assertInstanceOf(\WP_Error::class, $result, "Expected invalid tax ID to fail: {$invalid}");
        }
    }

    public function testBootstrapSourceHardeningContracts(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/fchub-fakturownia.php');

        $this->assertStringContainsString("wp_unschedule_hook('fchub_fakturownia_check_ksef_status')", $source);
        $this->assertStringContainsString("wp_create_nonce('wp_rest')", $source);
        $this->assertStringContainsString('ob_end_clean()', $source);
        $this->assertStringContainsString("whereIn('meta_key', \$metaKeys)", $source);
    }

    public function testIsCheckoutPageDetectsAllFluentCartCheckoutRoutesAndGatesOthers(): void
    {
        $method = new \ReflectionMethod(CheckoutFields::class, 'isCheckoutPage');

        $_GET = [];
        $GLOBALS['_fchub_test_is_admin'] = false;
        $this->assertFalse($method->invoke(null));

        foreach (['custom_checkout', 'modal_checkout', 'instant_checkout'] as $route) {
            $_GET = ['fluent-cart' => $route];
            $this->assertTrue($method->invoke(null), "Expected checkout route '{$route}' to match");
        }

        $_GET = ['fct_cart_hash' => 'abc123'];
        $this->assertTrue($method->invoke(null));

        $GLOBALS['_fchub_test_is_admin'] = true;
        $this->assertFalse($method->invoke(null));

        $_GET = [];
        $GLOBALS['_fchub_test_is_admin'] = false;

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Checkout/CheckoutFields.php');
        $this->assertStringContainsString("TemplateService::getCurrentFcPageType() === 'checkout'", $source);
    }

    public function testDetectTaxNoKindHandlesLetterThirdCharAndFormattedEuVatIds(): void
    {
        $handler = new InvoiceHandler(new FakturowniaAPI('testfirma', 'test-token'));
        $method = new \ReflectionMethod($handler, 'detectTaxNoKind');

        foreach (['ATU12345678', 'FRAB123456789', 'ESX1234567A', 'DE 123-456-789', 'at u12345678'] as $euVat) {
            $this->assertSame('nip_ue', $method->invoke($handler, $euVat, 'PL'), "Expected nip_ue for {$euVat}");
        }

        $this->assertSame('', $method->invoke($handler, 'PL 521-301-72-28', 'PL'));
        $this->assertSame('other', $method->invoke($handler, 'US-123456789', 'US'));
    }

    public function testAdminJsWrapsHistoryIdempotentlyAndTargetsFluentCartPluginApp(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/admin.js');
        $this->assertStringContainsString('__fchubFakturowniaHistoryWrapped', $source);
        $this->assertStringContainsString("wrapHistoryMethod('pushState')", $source);
        $this->assertStringContainsString("wrapHistoryMethod('replaceState')", $source);
        $this->assertStringContainsString("getElementById('fluent_cart_plugin_app')", $source);
    }
}
