<?php

namespace FChubP24\Tests\Unit;

use FChubP24\Gateway\Przelewy24Gateway;
use FChubP24\Gateway\Przelewy24Handler;
use FChubP24\Subscription\Przelewy24RenewalHandler;
use FChubP24\Tests\PhpInputStreamWrapper;
use FChubP24\Tests\TestSettings;
use FChubP24\Tests\WpSendJsonException;
use FluentCart\App\Models\OrderTransaction;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Models\SubscriptionMeta;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;
use PHPUnit\Framework\TestCase;

class Przelewy24HardeningRegressionTest extends TestCase
{
    private Przelewy24Gateway $gateway;
    private string $crcKey = '679175ea875c2776';
    private bool $phpInputOverridden = false;

    protected function setUp(): void
    {
        global $_fchub_test_wp_remote_request, $_fchub_test_as_actions, $_fchub_test_refund_calls, $_wp_transients;

        $_fchub_test_wp_remote_request = null;
        $_fchub_test_as_actions = [];
        $_fchub_test_refund_calls = [];
        $_wp_transients = [];
        unset($GLOBALS['wpdb']);

        \FluentCart_OrderTransaction::$mockResult = null;
        \FluentCart_OrderTransaction::$mockResults = [];
        \FluentCart_Order::$mockResults = [];
        \FluentCart_Subscription::$mockResult = null;
        \FluentCart_Subscription::$mockResults = [];
        \FluentCart_SubscriptionMeta::$mockResult = null;
        SubscriptionService::reset();

        $settings = new TestSettings([
            'is_active'        => 'yes',
            'enable_recurring' => 'yes',
            'test_merchant_id' => '383989',
            'test_shop_id'     => '383989',
            'test_crc_key'     => $this->crcKey,
            'test_api_key'     => 'ec201b57daf4a3e1f65825c04ca9b5b5',
        ]);

        $ref = new \ReflectionClass(Przelewy24Gateway::class);
        $this->gateway = $ref->newInstanceWithoutConstructor();
        $prop = $ref->getProperty('settings');
        $prop->setValue($this->gateway, $settings);
    }

    protected function tearDown(): void
    {
        global $_fchub_test_wp_remote_request, $_fchub_test_as_actions, $_fchub_test_refund_calls, $_wp_transients;

        $_fchub_test_wp_remote_request = null;
        $_fchub_test_as_actions = [];
        $_fchub_test_refund_calls = [];
        $_wp_transients = [];
        unset($GLOBALS['wpdb'], $_SERVER['REQUEST_METHOD'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR']);

        \FluentCart_OrderTransaction::$mockResult = null;
        \FluentCart_OrderTransaction::$mockResults = [];
        \FluentCart_Subscription::$mockResult = null;
        \FluentCart_Subscription::$mockResults = [];
        \FluentCart_SubscriptionMeta::$mockResult = null;
        SubscriptionService::reset();

        if ($this->phpInputOverridden) {
            stream_wrapper_restore('php');
            $this->phpInputOverridden = false;
        }
    }

    public function testRenewalIPNPreservesPendingSessionWhenRecordingFails(): void
    {
        $sessionId = 'renewal-keep-session-on-500';
        $sub = $this->makeSubscription(42, $sessionId, 5000);
        Subscription::$mockResults = [$sub];
        SubscriptionService::$shouldFail = true;
        $this->mockVerifySuccess();

        $response = $this->runIpn($this->buildPaymentNotification($sessionId, 701, 5000));

        $this->assertSame(500, $response->statusCode);
        $this->assertSame($sessionId, $sub->getMeta('_p24_pending_renewal_session'));
    }

    public function testRenewalIPNRejectsOriginAmountMismatch(): void
    {
        $sessionId = 'renewal-origin-mismatch';
        $sub = $this->makeSubscription(42, $sessionId, 5000);
        Subscription::$mockResults = [$sub];

        $notification = $this->buildPaymentNotification($sessionId, 702, 5000, 'PLN', ['originAmount' => 4500]);
        $response = $this->runIpn($notification);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame('Origin amount mismatch', $response->data['error']);
    }

    public function testRenewalIPNDeduplicatesAgainstExistingOrderTransaction(): void
    {
        $sessionId = 'renewal-idempotent-db';
        $sub = $this->makeSubscription(42, $sessionId, 5000);
        Subscription::$mockResults = [$sub];

        $existing = new OrderTransaction();
        $existing->uuid = 'other-uuid';
        $existing->vendor_charge_id = '703';
        $existing->payment_method = 'przelewy24';
        $existing->transaction_type = 'charge';
        $existing->subscription_id = 42;
        $existing->status = 'succeeded';
        \FluentCart_OrderTransaction::$mockResults = [$existing];

        $response = $this->runIpn($this->buildPaymentNotification($sessionId, 703, 5000));

        $this->assertSame(200, $response->statusCode);
        $this->assertNull(SubscriptionService::$lastRenewalData);
        $this->assertSame('', $sub->getMeta('_p24_pending_renewal_session'));
    }

    public function testRenewalIPNIdempotencyIgnoresForeignGatewayOrRefundTransactions(): void
    {
        $sessionId = 'renewal-scoped-idempotency';
        $sub = $this->makeSubscription(42, $sessionId, 5000);
        Subscription::$mockResults = [$sub];

        $foreignCharge = new OrderTransaction();
        $foreignCharge->uuid = 'stripe-uuid';
        $foreignCharge->vendor_charge_id = '709';
        $foreignCharge->payment_method = 'stripe';
        $foreignCharge->transaction_type = 'charge';
        $foreignCharge->subscription_id = 42;
        $foreignCharge->status = 'succeeded';

        $refundTx = new OrderTransaction();
        $refundTx->uuid = 'refund-uuid';
        $refundTx->vendor_charge_id = '709';
        $refundTx->payment_method = 'przelewy24';
        $refundTx->transaction_type = 'refund';
        $refundTx->subscription_id = 42;
        $refundTx->status = 'succeeded';

        \FluentCart_OrderTransaction::$mockResults = [$foreignCharge, $refundTx];
        $this->mockVerifySuccess();

        $response = $this->runIpn($this->buildPaymentNotification($sessionId, 709, 5000));

        $this->assertSame(200, $response->statusCode);
        $this->assertNotNull(SubscriptionService::$lastRenewalData);
        $this->assertSame('709', SubscriptionService::$lastRenewalData['vendor_charge_id']);
    }

    public function testRenewalIPNUsesDirectSubscriptionMetaLookup(): void
    {
        $sessionId = 'renewal-direct-meta-lookup';
        $sub = $this->makeSubscription(88, $sessionId, 5000);
        Subscription::$mockResult = $sub;

        $meta = new SubscriptionMeta();
        $meta->subscription_id = 88;
        $meta->meta_key = '_p24_pending_renewal_session';
        $meta->meta_value = $sessionId;
        \FluentCart_SubscriptionMeta::$mockResult = $meta;

        $this->mockVerifySuccess();
        $response = $this->runIpn($this->buildPaymentNotification($sessionId, 704, 5000));

        $this->assertSame(200, $response->statusCode);
        $this->assertSame(88, SubscriptionService::$lastRenewalData['subscription_id']);
    }

    public function testIPNReturns409WhenAdvisoryLockContends(): void
    {
        $GLOBALS['wpdb'] = new class {
            public function prepare(string $query, ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), $args);
            }

            public function get_var(string $sql): string
            {
                return str_contains($sql, 'GET_LOCK') ? '0' : '1';
            }
        };

        $response = $this->runIpn($this->buildPaymentNotification('contended-session', 705, 5000));

        $this->assertSame(409, $response->statusCode);
    }

    public function testRefundNotificationDeduplicatesAgainstExistingRefundTransactionWithoutTransient(): void
    {
        global $_fchub_test_refund_calls;

        $parentTx = new OrderTransaction();
        $parentTx->uuid = 'orig-charge-uuid';
        $parentTx->id = 10;
        $parentTx->order_id = 20;
        $parentTx->status = 'succeeded';
        $parentTx->total = 5000;
        $parentTx->currency = 'PLN';
        $parentTx->vendor_charge_id = '987654321';

        $existingRefund = new OrderTransaction();
        $existingRefund->uuid = 'refund-tx-uuid';
        $existingRefund->vendor_charge_id = 'refund-uuid-dup';
        $existingRefund->transaction_type = 'refund';
        $existingRefund->status = 'refunded';

        \FluentCart_OrderTransaction::$mockResults = [$parentTx, $existingRefund];

        $refundInput = $this->buildRefundNotification('orig-charge-uuid', 987654321, 'refund-uuid-dup', 2500);
        $response = $this->runIpn($refundInput);

        $this->assertSame(200, $response->statusCode);
        $this->assertEmpty($_fchub_test_refund_calls);
    }

    public function testRenewalHandlerSkipsWhenGatewayOrRecurringDisabled(): void
    {
        global $_fchub_test_wp_remote_request;
        $called = false;
        $_fchub_test_wp_remote_request = function () use (&$called) {
            $called = true;
            return ['response' => ['code' => 200], 'body' => '{}'];
        };

        $sub = $this->makeSubscription(42, '', 5000);
        $sub->updateMeta('_p24_card_ref_id', 'ref-123');
        Subscription::$mockResult = $sub;

        Przelewy24RenewalHandler::processRenewal(42, new TestSettings(['is_active' => 'no', 'enable_recurring' => 'yes']));
        Przelewy24RenewalHandler::processRenewal(42, new TestSettings(['is_active' => 'yes', 'enable_recurring' => 'no']));

        $this->assertFalse($called);
        $this->assertSame('', (string) $sub->getMeta('_p24_pending_renewal_session', ''));
    }

    public function testRenewalHandlerPreservesPendingSessionAndSchedulesWatchdogOn5xxTimeout(): void
    {
        global $_fchub_test_wp_remote_request, $_fchub_test_as_actions;

        $sub = $this->makeSubscription(42, '', 5000);
        $sub->updateMeta('_p24_card_ref_id', 'ref-123');
        Subscription::$mockResult = $sub;

        $_fchub_test_wp_remote_request = function ($url) {
            if (str_contains($url, '/transaction/register')) {
                return [
                    'response' => ['code' => 200],
                    'body'     => json_encode(['data' => ['token' => 'tok-502']]),
                ];
            }
            // Simulate network timeout (WP_Error -> code 502)
            return new \WP_Error('http_request_failed', 'Operation timed out');
        };

        Przelewy24RenewalHandler::processRenewal(42, new TestSettings([
            'is_active'        => 'yes',
            'enable_recurring' => 'yes',
            'test_merchant_id' => '383989',
            'test_shop_id'     => '383989',
            'test_crc_key'     => $this->crcKey,
            'test_api_key'     => 'api-key',
        ]));

        // Must preserve session so late IPN can still match and NOT schedule immediate double-charge.
        $pending = (string) $sub->getMeta('_p24_pending_renewal_session', '');
        $this->assertNotEmpty($pending);
        $this->assertSame('active', $sub->status);

        $reconciles = array_values(array_filter(
            $_fchub_test_as_actions,
            fn ($a) => $a['type'] === 'schedule' && $a['hook'] === Przelewy24RenewalHandler::RECONCILE_ACTION_HOOK
        ));
        $this->assertCount(1, $reconciles);
        $this->assertSame([42, $pending], $reconciles[0]['args']);

        // When watchdog fires without an IPN arriving, it clears session and marks failing/schedules retry.
        $_fchub_test_as_actions = [];
        Przelewy24RenewalHandler::reconcilePendingRenewal(42, $pending);
        $this->assertSame('', $sub->getMeta('_p24_pending_renewal_session'));
        $this->assertSame('failing', $sub->status);
        $this->assertSame(1, $sub->getMeta('_p24_retry_count'));
    }

    public function testGetOrderInfoUsesShortTimeoutAndNegativeCacheOnFailure(): void
    {
        global $_fchub_test_wp_remote_request, $_wp_transients;

        $capturedTimeout = null;
        $calls = 0;
        $_fchub_test_wp_remote_request = function ($url, $args) use (&$capturedTimeout, &$calls) {
            $calls++;
            $capturedTimeout = $args['timeout'] ?? null;
            return new \WP_Error('timeout', 'Timed out');
        };

        try {
            $this->gateway->getOrderInfo([]);
        } catch (WpSendJsonException $e) {
            $this->assertSame(200, $e->statusCode);
            $this->assertSame([], $e->data['payment_args']['methods']);
        }

        // Second call should hit 60s negative cache instead of calling P24 again.
        try {
            $this->gateway->getOrderInfo([]);
        } catch (WpSendJsonException $e) {
            $this->assertSame(200, $e->statusCode);
        }

        $this->assertSame(6, $capturedTimeout);
        $this->assertSame(1, $calls);
        $this->assertSame([], $_wp_transients['fchub_p24_methods_pl_test'] ?? null);
    }

    public function testValidateSettingsTestsSubmittedPaymentModeNotStoreOrderMode(): void
    {
        global $_fchub_test_wp_remote_request;

        $capturedUrl = null;
        $_fchub_test_wp_remote_request = function ($url) use (&$capturedUrl) {
            $capturedUrl = $url;
            return [
                'response' => ['code' => 200],
                'body'     => json_encode(['data' => true]),
            ];
        };

        // StoreSettings stub returns 'test', but submitted payment_mode is 'live'.
        $result = Przelewy24Gateway::validateSettings([
            'payment_mode'     => 'live',
            'live_merchant_id' => '999001',
            'live_shop_id'     => '999001',
            'live_crc_key'     => 'live-crc',
            'live_api_key'     => 'live-api',
        ]);

        $this->assertSame('success', $result['status']);
        $this->assertStringStartsWith('https://secure.przelewy24.pl/', (string) $capturedUrl);
    }

    public function testProcessRefundPrefersStoredP24SessionIdOverRegeneratedUuid(): void
    {
        global $_fchub_test_wp_remote_request;

        $capturedBody = null;
        $_fchub_test_wp_remote_request = function ($url, $args) use (&$capturedBody) {
            $capturedBody = json_decode($args['body'], true);
            return [
                'response' => ['code' => 201],
                'body'     => json_encode(['data' => [['status' => true]]]),
            ];
        };

        $tx = new OrderTransaction();
        $tx->id = 42;
        $tx->uuid = 'regenerated-uuid-after-retry';
        $tx->vendor_charge_id = '987654321';
        $tx->meta = ['p24_session_id' => 'original-p24-session-id'];

        $result = $this->gateway->processRefund($tx, 1000, []);

        $this->assertSame('success', $result['status']);
        $this->assertSame('original-p24-session-id', $capturedBody['refunds'][0]['sessionId']);
    }

    public function testBuildPsuDataIgnoresSpoofedForwardedForFromPublicRemoteAddr(): void
    {
        $ref = new \ReflectionClass(Przelewy24Handler::class);
        $handler = $ref->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($handler, 'buildPsuData');

        $_SERVER['REMOTE_ADDR'] = '203.0.113.45';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';

        $result = $method->invoke($handler);
        $this->assertSame('203.0.113.45', $result['IP']);

        $_SERVER['REMOTE_ADDR'] = 'not-an-ip';
        $this->assertSame([], $method->invoke($handler));
    }

    public function testReconcilePendingRenewalRespectsIpnAdvisoryLockAndExistingCharge(): void
    {
        $sessionId = 'reconcile-lock-race-session';
        $sub = $this->makeSubscription(42, $sessionId, 5000);
        Subscription::$mockResult = $sub;

        // 1. When IPN lock is held (GET_LOCK returns 0), watchdog must NOT wipe session or mark failing.
        $capturedLocks = [];
        $GLOBALS['wpdb'] = new class ($capturedLocks) {
            /** @var list<string> */
            public array $locks;

            public function __construct(array &$locks)
            {
                $this->locks = &$locks;
            }

            public function prepare(string $query, ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), $args);
            }

            public function get_var(string $sql): string
            {
                $this->locks[] = $sql;
                return str_contains($sql, 'GET_LOCK') ? '0' : '1';
            }
        };

        Przelewy24RenewalHandler::reconcilePendingRenewal(42, $sessionId);

        $expectedLockPrefix = 'fchub_p24_ipn_' . substr(hash('sha256', $sessionId), 0, 40);
        $this->assertStringContainsString($expectedLockPrefix, $capturedLocks[0] ?? '');
        $this->assertSame($sessionId, $sub->getMeta('_p24_pending_renewal_session'));
        $this->assertSame('active', $sub->status);

        // 2. When lock succeeds AND a succeeded charge already exists for this session, clear session without failing.
        unset($GLOBALS['wpdb']);
        $recorded = new OrderTransaction();
        $recorded->uuid = 'tx-renewal-uuid';
        $recorded->subscription_id = 42;
        $recorded->payment_method = 'przelewy24';
        $recorded->transaction_type = 'charge';
        $recorded->status = 'succeeded';
        $recorded->meta = ['p24_session_id' => $sessionId];
        \FluentCart_OrderTransaction::$mockResults = [$recorded];

        Przelewy24RenewalHandler::reconcilePendingRenewal(42, $sessionId);

        $this->assertSame('', $sub->getMeta('_p24_pending_renewal_session'));
        $this->assertSame('active', $sub->status);
        $this->assertNull($sub->getMeta('_p24_retry_count'));
    }

    public function testProcessRenewalSkipsWhenPendingSessionAlreadyExists(): void
    {
        global $_fchub_test_wp_remote_request;

        $apiCalled = false;
        $_fchub_test_wp_remote_request = function () use (&$apiCalled) {
            $apiCalled = true;
            return ['response' => ['code' => 200], 'body' => '{}'];
        };

        $sub = $this->makeSubscription(42, 'existing-in-flight-session', 5000);
        $sub->updateMeta('_p24_card_ref_id', 'ref-123');
        Subscription::$mockResult = $sub;

        Przelewy24RenewalHandler::processRenewal(42, new TestSettings([
            'is_active'        => 'yes',
            'enable_recurring' => 'yes',
            'test_merchant_id' => '383989',
            'test_shop_id'     => '383989',
            'test_crc_key'     => $this->crcKey,
            'test_api_key'     => 'api-key',
        ]));

        $this->assertFalse($apiCalled);
        $this->assertSame('existing-in-flight-session', $sub->getMeta('_p24_pending_renewal_session'));
    }

    public function testReceiptRedirectUsesPaymentHelperSuccessUrlWithoutStrippingSlash(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/fchub-p24.php');
        $this->assertStringContainsString('->successUrl($currentTransaction)', $source);
        $this->assertStringContainsString("'fct_redirect' => 'yes'", $source);
        $this->assertStringNotContainsString("rtrim((string) \$baseUrl, '/')", $source);
    }

    // --- Helpers ---

    private function makeSubscription(int $id, string $sessionId, int $amount): Subscription
    {
        $sub = new Subscription();
        $sub->id = $id;
        $sub->status = 'active';
        $sub->recurring_total = $amount;
        $sub->currency = 'PLN';
        if ($sessionId !== '') {
            $sub->updateMeta('_p24_pending_renewal_session', $sessionId);
        }
        return $sub;
    }

    private function buildPaymentNotification(
        string $sessionId,
        int $orderId,
        int $amount,
        string $currency = 'PLN',
        array $overrides = []
    ): array {
        $data = array_merge([
            'merchantId'   => 383989,
            'posId'        => 383989,
            'sessionId'    => $sessionId,
            'amount'       => $amount,
            'originAmount' => $amount,
            'currency'     => $currency,
            'orderId'      => $orderId,
            'methodId'     => 154,
            'statement'    => 'Renewal payment',
        ], $overrides);

        $signData = json_encode([
            'merchantId'   => (int) $data['merchantId'],
            'posId'        => (int) $data['posId'],
            'sessionId'    => $data['sessionId'],
            'amount'       => (int) $data['amount'],
            'originAmount' => (int) $data['originAmount'],
            'currency'     => $data['currency'],
            'orderId'      => (int) $data['orderId'],
            'methodId'     => (int) $data['methodId'],
            'statement'    => $data['statement'],
            'crc'          => $this->crcKey,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $data['sign'] = hash('sha384', $signData);

        return $data;
    }

    private function buildRefundNotification(string $sessionId, int $orderId, string $refundsUuid, int $amount): array
    {
        $data = [
            'orderId'     => $orderId,
            'sessionId'   => $sessionId,
            'refundsUuid' => $refundsUuid,
            'merchantId'  => 383989,
            'amount'      => $amount,
            'currency'    => 'PLN',
            'status'      => 0,
        ];

        $signData = json_encode([
            'orderId'     => (int) $data['orderId'],
            'sessionId'   => $data['sessionId'],
            'refundsUuid' => $data['refundsUuid'],
            'merchantId'  => (int) $data['merchantId'],
            'amount'      => (int) $data['amount'],
            'currency'    => $data['currency'],
            'status'      => (int) $data['status'],
            'crc'         => $this->crcKey,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $data['sign'] = hash('sha384', $signData);

        return $data;
    }

    private function runIpn(array $payload): WpSendJsonException
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', PhpInputStreamWrapper::class);
        PhpInputStreamWrapper::$input = json_encode($payload);
        $this->phpInputOverridden = true;

        $captured = null;
        try {
            $this->gateway->handleIPN();
        } catch (WpSendJsonException $e) {
            $captured = $e;
        }

        stream_wrapper_restore('php');
        $this->phpInputOverridden = false;

        $this->assertInstanceOf(WpSendJsonException::class, $captured);

        return $captured;
    }

    private function mockVerifySuccess(): void
    {
        global $_fchub_test_wp_remote_request;
        $_fchub_test_wp_remote_request = function () {
            return [
                'response' => ['code' => 200],
                'body'     => json_encode(['data' => ['status' => 'success']]),
            ];
        };
    }
}
