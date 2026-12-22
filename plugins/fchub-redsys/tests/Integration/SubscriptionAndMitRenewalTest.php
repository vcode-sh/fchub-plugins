<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Integration;

use FChubRedsys\Gateway\RedsysGateway;
use FChubRedsys\Gateway\RedsysSubscriptions;
use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Rest\RedsysMitRenewalResponseVerifier;
use FChubRedsys\Rest\RedsysRestClientInterface;
use FChubRedsys\Rest\RedsysRestConfiguration;
use FChubRedsys\Rest\RedsysRestHttpResponse;
use FChubRedsys\Rest\RedsysRestRequest;
use FChubRedsys\Rest\RedsysRestResponseException;
use FChubRedsys\Rest\RedsysRestSigner;
use FChubRedsys\Rest\RedsysRestTransportException;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLock;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysMitRenewalService;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalProcessor;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalScheduler;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntentBuilder;
use FChubRedsys\Support\Constants;
use FChubRedsys\Tests\Support\RedsysTestCase;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Payments\PaymentInstance;

final class SubscriptionAndMitRenewalTest extends RedsysTestCase
{
    private const FUTURE_BILLING_DATE = '2099-06-01 00:00:00';
    private const FUTURE_TIMESTAMP = 4083984000;

    public function testInitialSubscriptionIpnCapturesBoundCredentialAndSchedulesMitRenewal(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $order = $this->makeOrder(['id' => 501]);
        $tx = $this->makeTransaction($order, [
            'id' => 801,
            'uuid' => 'trx-sub-501',
            'subscription_id' => 51,
            'total' => 2900,
        ]);
        $subscription = new Subscription([
            'id' => 51,
            'uuid' => 'sub-51',
            'parent_order_id' => 501,
            'status' => 'intended',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
            'next_billing_date' => self::FUTURE_BILLING_DATE,
            'order' => $order,
            'latest_transaction' => $tx,
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        Subscription::seedRecords([$subscription]);

        $gateway = new RedsysGateway($settings);
        $instance = new PaymentInstance($order, $tx, $subscription);

        $gateway->makePaymentFromPaymentInstance($instance);
        $orderRef = (string) $tx->meta[Constants::META_ORDER_REFERENCE];

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => $orderRef,
            'Ds_Amount' => '2900',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'A1B2C3',
            'Ds_MerchantData' => 'trx-sub-501',
            'Ds_Merchant_Identifier' => 'cof-token-51',
            'Ds_Merchant_Cof_Txnid' => 'cof-txnid-51',
            'Ds_ExpiryDate' => '1229',
        ], $settings);

        $response = $this->captureJsonResponse(static fn () => $gateway->handleIPN());

        self::assertSame(200, $response->statusCode);
        self::assertSame('OK', $response->payload['status']);
        self::assertSame('active', $subscription->status);
        self::assertArrayHasKey(Constants::META_STORED_CREDENTIAL, $tx->meta);
        self::assertArrayHasKey('redsys_protected_version', $tx->meta[Constants::META_STORED_CREDENTIAL]);

        // Scheduler creates an Action Scheduler renewal job when activation event runs.
        (new RedsysSubscriptions($settings))->handleSubscriptionActivated(['subscription' => $subscription]);
        self::assertNotEmpty($GLOBALS['_fchub_redsys_test_scheduled_actions']);
    }

    public function testSubscriptionWithoutCofTokenActivatesAsManualFallbackInsteadOfStayingIntended(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $order = $this->makeOrder(['id' => 502]);
        $tx = $this->makeTransaction($order, [
            'id' => 802,
            'uuid' => 'trx-bizum-sub',
            'subscription_id' => 52,
            'total' => 2900,
        ]);
        $subscription = new Subscription([
            'id' => 52,
            'uuid' => 'sub-52',
            'parent_order_id' => 502,
            'status' => 'intended',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
            'next_billing_date' => self::FUTURE_BILLING_DATE,
            'order' => $order,
            'latest_transaction' => $tx,
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        Subscription::seedRecords([$subscription]);

        $gateway = new RedsysGateway($settings);
        $instance = new PaymentInstance($order, $tx, $subscription);

        $gateway->makePaymentFromPaymentInstance($instance);
        $orderRef = (string) $tx->meta[Constants::META_ORDER_REFERENCE];

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => $orderRef,
            'Ds_Amount' => '2900',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '654321',
            'Ds_ProcessedPayMethod' => '68',
            'Ds_MerchantData' => 'trx-bizum-sub',
        ], $settings);

        $this->captureJsonResponse(static fn () => $gateway->handleIPN());

        self::assertSame('active', $subscription->status);
        self::assertSame('manual', $subscription->collection_method);
        self::assertNotEmpty($GLOBALS['_fchub_redsys_test_subscription_logs']);
    }

    public function testScheduledMitRenewalSendsSignedCofRequestRotatesCredentialAndAdvancesBillingDate(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $subscription = $this->makeActiveSubscription(53, 'sub-53', '2900', 'EUR');
        $context = $this->makeRenewalContext('sub-53', '2417A91C4D53', 2900, 'EUR', $settings);
        $this->seedBoundCredential($subscription, 'sub-53', $settings, 'tok-old-53', 'cof-old-53');
        Subscription::seedRecords([$subscription]);

        $capturedRequest = null;
        $mitService = new RedsysMitRenewalService(
            new class ($capturedRequest, $settings) implements RedsysRestClientInterface {
                /** @param array<string, mixed>|null $captured */
                public function __construct(
                    private mixed &$captured,
                    private readonly \FChubRedsys\Gateway\RedsysSettings $settings
                ) {
                }

                public function send(RedsysRestRequest $request): RedsysRestHttpResponse
                {
                    $payload = RedsysMerchantParameters::decode($request->merchantParameters());
                    $this->captured = $payload;

                    $responsePayload = [
                        'Ds_Order' => (string) $payload['DS_MERCHANT_ORDER'],
                        'Ds_Amount' => (string) $payload['DS_MERCHANT_AMOUNT'],
                        'Ds_Currency' => (string) $payload['DS_MERCHANT_CURRENCY'],
                        'Ds_Response' => '0000',
                        'Ds_MerchantCode' => (string) $payload['DS_MERCHANT_MERCHANTCODE'],
                        'Ds_Terminal' => (string) $payload['DS_MERCHANT_TERMINAL'],
                        'Ds_AuthorisationCode' => 'MIT9A1',
                        'Ds_TransactionType' => '0',
                        'Ds_Merchant_Identifier' => 'tok-new-53',
                        'Ds_Merchant_Cof_Txnid' => 'cof-new-53',
                        'Ds_ExpiryDate' => '1230',
                    ];
                    $encoded = RedsysMerchantParameters::encode($responsePayload);
                    $signature = (new RedsysRestSigner())->signResponse(
                        $this->settings->getSignatureKeyForMode('test'),
                        $encoded,
                        $responsePayload['Ds_Order']
                    );

                    return new RedsysRestHttpResponse(200, json_encode([
                        'Ds_SignatureVersion' => Constants::SIGNATURE_VERSION,
                        'Ds_MerchantParameters' => $encoded,
                        'Ds_Signature' => $signature,
                    ], JSON_THROW_ON_ERROR));
                }
            }
        );

        $processor = new RedsysSubscriptionRenewalProcessor(
            static fn (RedsysMitRenewalContext $ctx, RedsysStoredCredential $cred) => $mitService->renew($ctx, $cred),
            static function (array $transactionData, object $subscription, array $subscriptionUpdateData): array {
                $recorded = \FluentCart\App\Modules\Subscriptions\Services\SubscriptionService::recordRenewalPayment(
                    $transactionData,
                    $subscription,
                    $subscriptionUpdateData
                );
                if ($subscription instanceof Subscription) {
                    \FluentCart\App\Modules\Subscriptions\Services\SubscriptionService::syncSubscriptionStates(
                        $subscription,
                        $subscriptionUpdateData
                    );
                }

                return $recorded;
            }
        );
        add_filter('fchub_redsys/subscription_renewal_processor', static fn (): RedsysSubscriptionRenewalProcessor => $processor);

        $scheduler = new RedsysSubscriptionRenewalScheduler();
        $scheduler->schedule(53, $context, self::FUTURE_TIMESTAMP);
        $scheduledActions = array_values($GLOBALS['_fchub_redsys_test_scheduled_actions']);
        $scheduled = $scheduledActions[0]['args'];
        (new RedsysSubscriptions($settings))->handleScheduledRenewal(
            $scheduled['subscription_id'],
            $scheduled['attempt'],
            $scheduled['context_id']
        );

        self::assertIsArray($capturedRequest);
        self::assertSame('N', $capturedRequest['DS_MERCHANT_COF_INI']);
        self::assertSame('R', $capturedRequest['DS_MERCHANT_COF_TYPE']);
        self::assertSame('MIT', $capturedRequest['DS_MERCHANT_EXCEP_SCA']);
        self::assertSame('true', $capturedRequest['DS_MERCHANT_DIRECTPAYMENT']);
        self::assertSame('cof-old-53', $capturedRequest['DS_MERCHANT_COF_TXNID']);
        self::assertArrayNotHasKey('DS_MERCHANT_EXPIRYDATE', $capturedRequest);
        self::assertCount(1, $GLOBALS['_fchub_redsys_test_recorded_renewals']);
        self::assertNotEmpty($GLOBALS['_fchub_redsys_test_recorded_renewals'][0]['subscription_update_args']['next_billing_date'] ?? '');

        $updatedCredential = RedsysStoredCredential::fromProtectedArrayForBinding(
            $subscription->getMeta(Constants::META_STORED_CREDENTIAL),
            [
                'scope' => 'subscription',
                'subscription_id' => '53',
                'subscription_reference' => 'sub-53',
                'mode' => 'test',
                'merchant_code' => '999008881',
                'terminal' => '1',
                'signature_key_fingerprint' => hash('sha256', $settings->getSignatureKeyForMode('test')),
            ]
        );
        self::assertSame('tok-new-53', $updatedCredential->merchantIdentifier());
        // PSD2/COF: initial CIT COF_TXNID must be preserved across subsequent MIT responses.
        self::assertSame('cof-old-53', $updatedCredential->cofTransactionId());
        self::assertSame('1230', $updatedCredential->expiryDate());
    }

    public function testScheduledMitRenewalGuardsPreventDoubleChargeOnLockTransportErrorAndWrongCredentialBinding(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);

        // 1. Transport error marks failing (unknown_needs_review) and blocks automatic double charge.
        $subTimeout = $this->makeActiveSubscription(54, 'sub-54', '2900', 'EUR');
        $ctxTimeout = $this->makeRenewalContext('sub-54', '2417A91C4D54', 2900, 'EUR', $settings);
        $this->seedBoundCredential($subTimeout, 'sub-54', $settings, 'tok-54', 'cof-54');

        // 2. Locked attempt is skipped without charging.
        $subLocked = $this->makeActiveSubscription(55, 'sub-55', '2900', 'EUR');
        $ctxLocked = $this->makeRenewalContext('sub-55', '2417A91C4D55', 2900, 'EUR', $settings);
        $this->seedBoundCredential($subLocked, 'sub-55', $settings, 'tok-55', 'cof-55');

        // 3. Credential copied from another subscription fails binding verification and expires without charging.
        $subStolen = $this->makeActiveSubscription(56, 'sub-56', '2900', 'EUR');
        $ctxStolen = $this->makeRenewalContext('sub-56', '2417A91C4D56', 2900, 'EUR', $settings);
        $this->seedBoundCredential($subStolen, 'sub-OTHER', $settings, 'tok-other', 'cof-other');

        Subscription::seedRecords([$subTimeout, $subLocked, $subStolen]);

        $chargeCalls = 0;
        $failingProcessor = new RedsysSubscriptionRenewalProcessor(
            static function () use (&$chargeCalls): never {
                ++$chargeCalls;

                throw new RedsysRestTransportException('Gateway timeout');
            }
        );
        add_filter('fchub_redsys/subscription_renewal_processor', static fn (): RedsysSubscriptionRenewalProcessor => $failingProcessor);

        $scheduler = new RedsysSubscriptionRenewalScheduler();
        $scheduler->schedule(54, $ctxTimeout, self::FUTURE_TIMESTAMP);
        $scheduler->schedule(55, $ctxLocked, self::FUTURE_TIMESTAMP);
        $scheduler->schedule(56, $ctxStolen, self::FUTURE_TIMESTAMP);
        $scheduledActions = array_values($GLOBALS['_fchub_redsys_test_scheduled_actions']);
        $argsTimeout = $scheduledActions[0]['args'];
        $argsLocked = $scheduledActions[1]['args'];
        $argsStolen = $scheduledActions[2]['args'];

        $subscriptions = new RedsysSubscriptions($settings);

        // Timeout fires once; second invocation is blocked by processed context + ledger.
        $subscriptions->handleScheduledRenewal(
            $argsTimeout['subscription_id'],
            $argsTimeout['attempt'],
            $argsTimeout['context_id']
        );
        $subscriptions->handleScheduledRenewal(
            $argsTimeout['subscription_id'],
            $argsTimeout['attempt'],
            $argsTimeout['context_id']
        );
        self::assertSame(1, $chargeCalls);
        self::assertSame('failing', $subTimeout->status);

        // Locked attempt does not invoke Redsys.
        $lock = new RedsysMitRenewalAttemptLock();
        self::assertTrue($lock->acquire(55, 1));
        $subscriptions->handleScheduledRenewal(
            $argsLocked['subscription_id'],
            $argsLocked['attempt'],
            $argsLocked['context_id']
        );
        $lock->release(55, 1);
        self::assertSame(1, $chargeCalls);

        // Stolen cross-subscription credential never charges and expires subscription.
        $subscriptions->handleScheduledRenewal(
            $argsStolen['subscription_id'],
            $argsStolen['attempt'],
            $argsStolen['context_id']
        );
        self::assertSame(1, $chargeCalls);
        self::assertSame('expired', $subStolen->status);
    }

    public function testGatewayChargeRenewalSupportsFluentCartSystemSubscriptionOffSessionFlow(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $order = $this->makeOrder(['id' => 570, 'mode' => 'test', 'currency' => 'JPY', 'total_amount' => 50000]);
        $tx = $this->makeTransaction($order, [
            'id' => 870,
            'uuid' => 'trx-sys-renewal-57',
            'currency' => 'JPY',
            'total' => 50000,
        ]);
        $subscription = $this->makeActiveSubscription(57, 'sub-57', '50000', 'JPY');
        $subscription->vendor_subscription_id = 'sub-57';
        $this->seedBoundCredential($subscription, 'sub-57', $settings, 'tok-57', 'cof-57');

        $mitService = new RedsysMitRenewalService(
            new class ($settings) implements RedsysRestClientInterface {
                public function __construct(private readonly \FChubRedsys\Gateway\RedsysSettings $settings)
                {
                }

                public function send(RedsysRestRequest $request): RedsysRestHttpResponse
                {
                    $payload = RedsysMerchantParameters::decode($request->merchantParameters());
                    $responsePayload = [
                        'Ds_Order' => (string) $payload['DS_MERCHANT_ORDER'],
                        'Ds_Amount' => (string) $payload['DS_MERCHANT_AMOUNT'],
                        'Ds_Currency' => '392',
                        'Ds_Response' => '0000',
                        'Ds_MerchantCode' => '999008881',
                        'Ds_Terminal' => '1',
                        'Ds_AuthorisationCode' => 'JPY01A',
                        'Ds_TransactionType' => '0',
                    ];
                    $encoded = RedsysMerchantParameters::encode($responsePayload);
                    $signature = (new RedsysRestSigner())->signResponse(
                        $this->settings->getSignatureKeyForMode('test'),
                        $encoded,
                        $responsePayload['Ds_Order']
                    );

                    return new RedsysRestHttpResponse(200, json_encode([
                        'Ds_SignatureVersion' => Constants::SIGNATURE_VERSION,
                        'Ds_MerchantParameters' => $encoded,
                        'Ds_Signature' => $signature,
                    ], JSON_THROW_ON_ERROR));
                }
            }
        );
        add_filter('fchub_redsys/mit_renewal_service', static fn (): RedsysMitRenewalService => $mitService);

        $instance = new PaymentInstance($order, $tx, $subscription);

        $result = (new RedsysGateway($settings))->chargeRenewal($instance, ['attempt' => 1]);

        self::assertTrue($result);
        self::assertSame('succeeded', $tx->status);
        self::assertSame(50000, $GLOBALS['_fchub_redsys_gateway_updates'][0]['transaction_data']['total']);
        self::assertSame(
            hash('sha256', $settings->getSignatureKeyForMode('test')),
            $tx->meta[Constants::META_SIGNATURE_KEY_FINGERPRINT] ?? null
        );

        // Already-succeeded transaction must never be double-charged.
        $alreadyPaid = (new RedsysGateway($settings))->chargeRenewal($instance, ['attempt' => 1]);
        self::assertInstanceOf(\WP_Error::class, $alreadyPaid);
        self::assertSame('redsys_renewal_already_paid', $alreadyPaid->get_error_code());

        // Concurrent lock blocks parallel chargeRenewal() on a pending transaction.
        $pendingTx = $this->makeTransaction($order, [
            'id' => 871,
            'uuid' => 'trx-sys-renewal-57-locked',
            'currency' => 'JPY',
            'total' => 50000,
        ]);
        $lock = new RedsysMitRenewalAttemptLock();
        self::assertTrue($lock->acquire('57', 2));
        $lockedResult = (new RedsysGateway($settings))->chargeRenewal(
            new PaymentInstance($order, $pendingTx, $subscription),
            ['attempt' => 2]
        );
        $lock->release('57', 2);
        self::assertInstanceOf(\WP_Error::class, $lockedResult);
        self::assertSame('redsys_renewal_locked', $lockedResult->get_error_code());
    }

    public function testSystemAndManualSubscriptionsAreNotDualScheduledAndSoftDeclineReschedulesWithFreshOrder(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $subscriptions = new RedsysSubscriptions($settings);

        // 1. Store-managed ('system') and 'manual' subscriptions must not be scheduled by RedsysSubscriptions.
        $systemSub = $this->makeActiveSubscription(61, 'sub-61', '2900', 'EUR');
        $systemSub->collection_method = 'system';
        $this->seedBoundCredential($systemSub, 'sub-61', $settings, 'tok-61', 'cof-61');

        $manualSub = $this->makeActiveSubscription(62, 'sub-62', '2900', 'EUR');
        $manualSub->collection_method = 'manual';
        $this->seedBoundCredential($manualSub, 'sub-62', $settings, 'tok-62', 'cof-62');

        $subscriptions->handleSubscriptionActivated(['subscription' => $systemSub]);
        $subscriptions->handleSubscriptionActivated(['subscription' => $manualSub]);
        self::assertSame([], $GLOBALS['_fchub_redsys_test_scheduled_actions']);

        // 2. Recoverable soft decline (0116) marks failing and schedules attempt 2 with a fresh Ds_Order.
        $softSub = $this->makeActiveSubscription(63, 'sub-63', '2900', 'EUR');
        $softContext = $this->makeRenewalContext('sub-63', '2417A91C4D63', 2900, 'EUR', $settings);
        $this->seedBoundCredential($softSub, 'sub-63', $settings, 'tok-63', 'cof-63');

        // 3. Hard decline (0101 expired card) expires immediately without rescheduling.
        $hardSub = $this->makeActiveSubscription(64, 'sub-64', '2900', 'EUR');
        $hardContext = $this->makeRenewalContext('sub-64', '2417A91C4D64', 2900, 'EUR', $settings);
        $this->seedBoundCredential($hardSub, 'sub-64', $settings, 'tok-64', 'cof-64');

        Subscription::seedRecords([$softSub, $hardSub]);

        $mitService = new RedsysMitRenewalService(
            new class ($settings) implements RedsysRestClientInterface {
                public function __construct(private readonly \FChubRedsys\Gateway\RedsysSettings $settings)
                {
                }

                public function send(RedsysRestRequest $request): RedsysRestHttpResponse
                {
                    $payload = RedsysMerchantParameters::decode($request->merchantParameters());
                    $orderRef = (string) $payload['DS_MERCHANT_ORDER'];
                    $responseCode = $orderRef === '2417A91C4D63' ? '0116' : '0101';
                    $responsePayload = [
                        'Ds_Order' => $orderRef,
                        'Ds_Amount' => (string) $payload['DS_MERCHANT_AMOUNT'],
                        'Ds_Currency' => '978',
                        'Ds_Response' => $responseCode,
                        'Ds_MerchantCode' => '999008881',
                        'Ds_Terminal' => '1',
                        'Ds_TransactionType' => '0',
                    ];
                    $encoded = RedsysMerchantParameters::encode($responsePayload);
                    $signature = (new RedsysRestSigner())->signResponse(
                        $this->settings->getSignatureKeyForMode('test'),
                        $encoded,
                        $orderRef
                    );

                    return new RedsysRestHttpResponse(200, json_encode([
                        'Ds_SignatureVersion' => Constants::SIGNATURE_VERSION,
                        'Ds_MerchantParameters' => $encoded,
                        'Ds_Signature' => $signature,
                    ], JSON_THROW_ON_ERROR));
                }
            }
        );

        $processor = new RedsysSubscriptionRenewalProcessor(
            static fn (RedsysMitRenewalContext $ctx, RedsysStoredCredential $cred) => $mitService->renew($ctx, $cred),
            static function (array $transactionData, object $subscription, array $subscriptionUpdateData): array {
                $recorded = \FluentCart\App\Modules\Subscriptions\Services\SubscriptionService::recordRenewalPayment(
                    $transactionData,
                    $subscription,
                    $subscriptionUpdateData
                );
                if ($subscription instanceof Subscription) {
                    \FluentCart\App\Modules\Subscriptions\Services\SubscriptionService::syncSubscriptionStates(
                        $subscription,
                        $subscriptionUpdateData
                    );
                }

                return $recorded;
            }
        );
        add_filter('fchub_redsys/subscription_renewal_processor', static fn (): RedsysSubscriptionRenewalProcessor => $processor);

        $scheduler = new RedsysSubscriptionRenewalScheduler();
        $scheduler->schedule(63, $softContext, self::FUTURE_TIMESTAMP);
        $scheduler->schedule(64, $hardContext, self::FUTURE_TIMESTAMP);

        $initialActions = array_values($GLOBALS['_fchub_redsys_test_scheduled_actions']);
        $softArgs = $initialActions[0]['args'];
        $hardArgs = $initialActions[1]['args'];

        $subscriptions->handleScheduledRenewal($softArgs['subscription_id'], $softArgs['attempt'], $softArgs['context_id']);
        $subscriptions->handleScheduledRenewal($hardArgs['subscription_id'], $hardArgs['attempt'], $hardArgs['context_id']);

        self::assertSame('failing', $softSub->status);
        $retryContext = $scheduler->getContext(63, 2);
        self::assertInstanceOf(RedsysMitRenewalContext::class, $retryContext);
        self::assertNotSame($softContext->orderReference, $retryContext->orderReference);

        self::assertSame('expired', $hardSub->status);
        self::assertNull($scheduler->getContext(64));
    }

    public function testRetryRotatesOrderReferenceLockReleasesOnExceptionAndWpErrorRecordingTriggersReview(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $context1 = $this->makeRenewalContext('sub-58', '2417A91C4D58', 2900, 'EUR', $settings);
        $scheduler = new RedsysSubscriptionRenewalScheduler();

        self::assertTrue($scheduler->schedule(58, $context1, self::FUTURE_TIMESTAMP));
        self::assertTrue($scheduler->rescheduleRecoverableFailure(58, 1, self::FUTURE_TIMESTAMP + 3600));

        $context2 = $scheduler->getContext(58, 2);
        self::assertInstanceOf(RedsysMitRenewalContext::class, $context2);
        self::assertSame(2, $context2->attempt);
        // Must generate a fresh unique order reference to prevent Redsys SIS0051 duplicate order rejection.
        self::assertNotSame($context1->orderReference, $context2->orderReference);

        $context3 = $context2->withAttempt(3);
        self::assertNotSame($context2->orderReference, $context3->orderReference);
        self::assertNotSame($context1->orderReference, $context3->orderReference);

        // Lock must release cleanly when the callback throws.
        $lock = new RedsysMitRenewalAttemptLock();
        try {
            $lock->run(58, 2, static function (): never {
                throw new \RuntimeException('Simulated failure inside lock');
            });
            self::fail('Expected callback exception to propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated failure inside lock', $exception->getMessage());
        }
        self::assertFalse($lock->isLocked(58, 2));
        self::assertTrue($lock->acquire(58, 2));
        $lock->release(58, 2);

        // WP_Error returned by SubscriptionService::recordRenewalPayment must surface as remote_success_needs_review.
        $subscription = $this->makeActiveSubscription(58, 'sub-58', '2900', 'EUR');
        $credential = new RedsysStoredCredential('tok-58', 'cof-58', '1229');
        $runtimeContext = new RedsysMitRenewalContext(
            'sub-58',
            '2417A91C4D58',
            2900,
            'EUR',
            'Subscription renewal sub-58',
            1,
            'test',
            '999008881',
            '1',
            $settings->getSignatureKeyForMode('test')
        );
        $mitResult = (new RedsysMitRenewalResponseVerifier($runtimeContext->restConfiguration()))->verify(
            $runtimeContext,
            $credential,
            $this->signedMitResponse($runtimeContext->restConfiguration(), [
                'Ds_Order' => '2417A91C4D58',
                'Ds_Amount' => '2900',
                'Ds_Currency' => '978',
                'Ds_Response' => '0000',
                'Ds_MerchantCode' => '999008881',
                'Ds_Terminal' => '1',
                'Ds_AuthorisationCode' => 'MIT58A',
                'Ds_TransactionType' => '0',
                'Ds_ExpiryDate' => null,
                'Ds_EMV3DS' => ['protocolVersion' => '2.2.0'],
            ])
        );
        self::assertTrue($mitResult->isSuccessful());

        $processor = new RedsysSubscriptionRenewalProcessor(
            static fn (): \FChubRedsys\Subscription\RedsysMitRenewalResult => $mitResult,
            static fn (): \WP_Error => new \WP_Error('renewal_failed', 'DB write failed after Redsys charge')
        );
        $outcome = $processor->process($subscription, $runtimeContext, $credential, 1);

        self::assertSame('remote_success_needs_review', $outcome['outcome']);
        self::assertSame('failing', $subscription->status);
        self::assertStringContainsString('DB write failed', (string) ($outcome['reason'] ?? ''));

        // MIT verifier must NOT treat refund code 0900 as payment success, and must reject 0000 without auth code.
        $refundCodeResult = (new RedsysMitRenewalResponseVerifier($runtimeContext->restConfiguration()))->verify(
            $runtimeContext,
            $credential,
            $this->signedMitResponse($runtimeContext->restConfiguration(), [
                'Ds_Order' => '2417A91C4D58',
                'Ds_Amount' => '2900',
                'Ds_Currency' => '978',
                'Ds_Response' => '0900',
                'Ds_MerchantCode' => '999008881',
                'Ds_Terminal' => '1',
                'Ds_TransactionType' => '0',
            ])
        );
        self::assertFalse($refundCodeResult->isSuccessful());

        try {
            (new RedsysMitRenewalResponseVerifier($runtimeContext->restConfiguration()))->verify(
                $runtimeContext,
                $credential,
                $this->signedMitResponse($runtimeContext->restConfiguration(), [
                    'Ds_Order' => '2417A91C4D58',
                    'Ds_Amount' => '2900',
                    'Ds_Currency' => '978',
                    'Ds_Response' => '0000',
                    'Ds_MerchantCode' => '999008881',
                    'Ds_Terminal' => '1',
                    'Ds_TransactionType' => '0',
                ])
            );
            self::fail('Expected MIT success without authorisation code to fail.');
        } catch (RedsysRestResponseException) {
            self::assertTrue(true);
        }

        // Authorised MIT response with Redsys "++++++" placeholder must still fail auth-code validation.
        try {
            (new RedsysMitRenewalResponseVerifier($runtimeContext->restConfiguration()))->verify(
                $runtimeContext,
                $credential,
                $this->signedMitResponse($runtimeContext->restConfiguration(), [
                    'Ds_Order' => '2417A91C4D58',
                    'Ds_Amount' => '2900',
                    'Ds_Currency' => '978',
                    'Ds_Response' => '0000',
                    'Ds_AuthorisationCode' => '++++++',
                    'Ds_MerchantCode' => '999008881',
                    'Ds_Terminal' => '1',
                    'Ds_TransactionType' => '0',
                ])
            );
            self::fail('Expected MIT success with placeholder authorisation code to fail.');
        } catch (RedsysRestResponseException) {
            self::assertTrue(true);
        }

        // Tokenization intent supports all official Redsys COF types and rejects invalid ones.
        $intentBuilder = new RedsysSubscriptionTokenizationIntentBuilder($settings);
        $tx = (object) ['uuid' => 'trx-cof-test'];
        $installmentIntent = $intentBuilder->build($subscription, $tx, '2417A91C4D59', 'I');
        self::assertSame('REQUIRED', $installmentIntent->merchantParameters()['DS_MERCHANT_IDENTIFIER']);
        self::assertSame('S', $installmentIntent->merchantParameters()['DS_MERCHANT_COF_INI']);
        self::assertSame('I', $installmentIntent->merchantParameters()['DS_MERCHANT_COF_TYPE']);

        $this->expectException(\InvalidArgumentException::class);
        $intentBuilder->build($subscription, $tx, '2417A91C4D59', 'Z');
    }

    public function testThreeAttemptSoftDeclineLoopWithPlusAuthCodeExpiresAndSecondAttemptSuccessAdvancesBillingCycle(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $subscriptions = new RedsysSubscriptions($settings);
        $scheduler = new RedsysSubscriptionRenewalScheduler();

        // 1. Exhaust 3 soft declines (0116 + Ds_AuthorisationCode "++++++") -> expired, attempt counter reset.
        $exhaustSub = $this->makeActiveSubscription(71, 'sub-71', '2900', 'EUR');
        $exhaustSub->billing_interval = 'monthly';
        $exhaustCtx = $this->makeRenewalContext('sub-71', '2417A91C4D71', 2900, 'EUR', $settings);
        $this->seedBoundCredential($exhaustSub, 'sub-71', $settings, 'tok-71', 'cof-71');

        // 2. Soft decline on attempt 1, then success on attempt 2 -> advances monthly next_billing_date and stores key fingerprint.
        $recoverSub = $this->makeActiveSubscription(72, 'sub-72', '2900', 'EUR');
        $recoverSub->billing_interval = 'monthly';
        $recoverSub->next_billing_date = '2099-01-31 10:00:00';
        $recoverCtx = $this->makeRenewalContext('sub-72', '2417A91C4D72', 2900, 'EUR', $settings);
        $this->seedBoundCredential($recoverSub, 'sub-72', $settings, 'tok-72', 'cof-72');

        Subscription::seedRecords([$exhaustSub, $recoverSub]);

        $sentOrders = [];
        $mitService = new RedsysMitRenewalService(
            new class ($settings, $sentOrders) implements RedsysRestClientInterface {
                /** @param list<string> $sentOrders */
                public function __construct(
                    private readonly \FChubRedsys\Gateway\RedsysSettings $settings,
                    private array &$sentOrders
                ) {
                }

                public function send(RedsysRestRequest $request): RedsysRestHttpResponse
                {
                    $payload = RedsysMerchantParameters::decode($request->merchantParameters());
                    $orderRef = (string) $payload['DS_MERCHANT_ORDER'];
                    $this->sentOrders[] = $orderRef;

                    // RecoverSub attempt 2 succeeds (description references sub-72 and order != initial).
                    $description = (string) ($payload['DS_MERCHANT_PRODUCTDESCRIPTION'] ?? '');
                    $succeed = str_contains($description, 'sub-72') && $orderRef !== '2417A91C4D72';

                    $responsePayload = [
                        'Ds_Order' => $orderRef,
                        'Ds_Amount' => (string) $payload['DS_MERCHANT_AMOUNT'],
                        'Ds_Currency' => '978',
                        'Ds_Response' => $succeed ? '0000' : '0116',
                        'Ds_AuthorisationCode' => $succeed ? 'REC02A' : '++++++',
                        'Ds_MerchantCode' => '999008881',
                        'Ds_Terminal' => '1',
                        'Ds_TransactionType' => '0',
                    ];
                    $encoded = RedsysMerchantParameters::encode($responsePayload);
                    $signature = (new RedsysRestSigner())->signResponse(
                        $this->settings->getSignatureKeyForMode('test'),
                        $encoded,
                        $orderRef
                    );

                    return new RedsysRestHttpResponse(200, json_encode([
                        'Ds_SignatureVersion' => Constants::SIGNATURE_VERSION,
                        'Ds_MerchantParameters' => $encoded,
                        'Ds_Signature' => $signature,
                    ], JSON_THROW_ON_ERROR));
                }
            }
        );

        $processor = new RedsysSubscriptionRenewalProcessor(
            static fn (RedsysMitRenewalContext $ctx, RedsysStoredCredential $cred) => $mitService->renew($ctx, $cred),
            static function (array $transactionData, object $subscription, array $subscriptionUpdateData): array {
                $recorded = \FluentCart\App\Modules\Subscriptions\Services\SubscriptionService::recordRenewalPayment(
                    $transactionData,
                    $subscription,
                    $subscriptionUpdateData
                );
                if ($subscription instanceof Subscription) {
                    \FluentCart\App\Modules\Subscriptions\Services\SubscriptionService::syncSubscriptionStates(
                        $subscription,
                        $subscriptionUpdateData
                    );
                }

                return $recorded;
            }
        );
        add_filter('fchub_redsys/subscription_renewal_processor', static fn (): RedsysSubscriptionRenewalProcessor => $processor);

        // Schedule and run all 3 attempts for sub-71.
        $scheduler->schedule(71, $exhaustCtx, self::FUTURE_TIMESTAMP);
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $ctx = $scheduler->getContext(71, $attempt);
            self::assertInstanceOf(RedsysMitRenewalContext::class, $ctx);
            $subscriptions->handleScheduledRenewal('71', $attempt, $ctx->fingerprint());
        }

        self::assertSame('expired', $exhaustSub->status);
        self::assertNull($scheduler->getContext(71));
        self::assertSame('1', $exhaustSub->getMeta('redsys_renewal_next_attempt'));
        self::assertCount(3, array_unique($sentOrders));

        // Schedule and run attempt 1 (soft decline) then attempt 2 (success) for sub-72.
        $scheduler->schedule(72, $recoverCtx, self::FUTURE_TIMESTAMP);
        $ctx1 = $scheduler->getContext(72, 1);
        self::assertInstanceOf(RedsysMitRenewalContext::class, $ctx1);
        $subscriptions->handleScheduledRenewal('72', 1, $ctx1->fingerprint());
        self::assertSame('failing', $recoverSub->status);

        $ctx2 = $scheduler->getContext(72, 2);
        self::assertInstanceOf(RedsysMitRenewalContext::class, $ctx2);
        self::assertNotSame($ctx1->orderReference, $ctx2->orderReference);
        $subscriptions->handleScheduledRenewal('72', 2, $ctx2->fingerprint());

        self::assertSame('active', $recoverSub->status);
        self::assertCount(1, $GLOBALS['_fchub_redsys_test_recorded_renewals']);
        $recorded = $GLOBALS['_fchub_redsys_test_recorded_renewals'][0];
        // Jan 31 + 1 month clamps cleanly to Feb 28, 2099 (NOT returning the old Jan 31 date).
        self::assertSame('2099-02-28 10:00:00', $recorded['subscription_update_args']['next_billing_date'] ?? null);
        self::assertSame(
            hash('sha256', $settings->getSignatureKeyForMode('test')),
            $recorded['transaction_data']['meta'][Constants::META_SIGNATURE_KEY_FINGERPRINT] ?? null
        );
        // Next cycle is scheduled automatically using uuid fallback even without redsys_subscription_reference meta.
        $nextCycleCtx = $scheduler->getContext(72, 1);
        self::assertInstanceOf(RedsysMitRenewalContext::class, $nextCycleCtx);
        self::assertNotSame($ctx2->orderReference, $nextCycleCtx->orderReference);
    }

    public function testPausedSubscriptionIsNotChargedContextStoreAcceptsWpStringOneAndCancelClearsContext(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $subscriptions = new RedsysSubscriptions($settings);
        $scheduler = new RedsysSubscriptionRenewalScheduler();

        // 1. Paused subscription must never be charged and reSync preserves paused status.
        $pausedSub = $this->makeActiveSubscription(73, 'sub-73', '2900', 'EUR');
        $pausedSub->status = 'paused';
        $pausedSub->updateMeta('redsys_renewal_last_outcome', 'success');
        $pausedCtx = $this->makeRenewalContext('sub-73', '2417A91C4D73', 2900, 'EUR', $settings);
        $this->seedBoundCredential($pausedSub, 'sub-73', $settings, 'tok-73', 'cof-73');
        Subscription::seedRecords([$pausedSub]);

        $chargeCalls = 0;
        $processor = new RedsysSubscriptionRenewalProcessor(
            static function () use (&$chargeCalls): never {
                ++$chargeCalls;

                throw new \RuntimeException('Paused subscription must never be charged.');
            }
        );
        add_filter('fchub_redsys/subscription_renewal_processor', static fn (): RedsysSubscriptionRenewalProcessor => $processor);

        $scheduler->schedule(73, $pausedCtx, self::FUTURE_TIMESTAMP);
        $subscriptions->handleScheduledRenewal('73', 1, $pausedCtx->fingerprint());
        self::assertSame(0, $chargeCalls);
        self::assertNull($scheduler->getContext(73));

        $resynced = $subscriptions->reSyncSubscriptionFromRemote($pausedSub);
        self::assertSame('paused', $resynced->status);

        // 2. Processed context detection must work with WordPress's serialized string '1' from wp_options.
        $contextStore = new \FChubRedsys\Subscription\RedsysSubscriptionRenewalContextStore();
        $contextStore->markProcessed(74, $pausedCtx);
        self::assertTrue($contextStore->isProcessed(74, $pausedCtx));

        // 3. cancel() clears stored renewal context when subscription_id is passed.
        $scheduler->schedule(75, $pausedCtx, self::FUTURE_TIMESTAMP);
        self::assertNotNull($scheduler->getContext(75));
        $cancelResult = $subscriptions->cancel('sub-75', ['subscription_id' => 75]);
        self::assertSame('canceled', $cancelResult['status']);
        self::assertNull($scheduler->getContext(75));
    }

    public function testSystemSubscriptionPersistsCofAfterStatusActivationHandlesRenewalConversionAndReturnsProcessingTimeout(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $gateway = new RedsysGateway($settings);

        // 1. System subscription already flipped to 'active' (as StatusHelper::syncOrderStatuses does)
        // must still persist META_STORED_CREDENTIAL & active_payment_method without setting vendor_subscription_id.
        $sysOrder = $this->makeOrder(['id' => 580, 'total_amount' => 2900]);
        $sysSub = new Subscription([
            'id' => 76,
            'uuid' => 'sub-76',
            'parent_order_id' => 580,
            'status' => 'active',
            'collection_method' => 'system',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
            'next_billing_date' => self::FUTURE_BILLING_DATE,
            'order' => $sysOrder,
        ]);
        $sysTx = $this->makeTransaction($sysOrder, [
            'id' => 880,
            'uuid' => 'trx-sys-76',
            'subscription_id' => 76,
            'total' => 2900,
        ]);
        $this->seedOrders($sysOrder);
        $this->seedTransactions($sysTx);
        Subscription::seedRecords([$sysSub]);

        $gateway->makePaymentFromPaymentInstance(new PaymentInstance($sysOrder, $sysTx, $sysSub));
        $sysRef = (string) $sysTx->meta[Constants::META_ORDER_REFERENCE];

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => $sysRef,
            'Ds_Amount' => '2900',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'SYS76A',
            'Ds_MerchantData' => 'trx-sys-76',
            'Ds_Merchant_Identifier' => 'tok-sys-76',
            'Ds_Merchant_Cof_Txnid' => 'cof-sys-76',
            'Ds_ExpiryDate' => '1230',
        ], $settings);
        $ipnResponse = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $ipnResponse->statusCode);
        self::assertIsArray($sysSub->getMeta(Constants::META_STORED_CREDENTIAL, null));
        self::assertSame('', trim((string) ($sysSub->vendor_subscription_id ?? '')));
        $activeMethod = $sysSub->getMeta('active_payment_method', []);
        self::assertIsArray($activeMethod);
        self::assertNotEmpty($activeMethod['vendor_method_id'] ?? '');

        // 2. Renewal order with convert_to_system promotes a manual subscription to system and saves COF.
        $convOrder = $this->makeOrder(['id' => 581, 'type' => 'renewal', 'total_amount' => 2900]);
        $manualSub = new Subscription([
            'id' => 77,
            'uuid' => 'sub-77',
            'parent_order_id' => 580,
            'status' => 'active',
            'collection_method' => 'manual',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
            'next_billing_date' => self::FUTURE_BILLING_DATE,
            'order' => $convOrder,
        ]);
        $convTx = $this->makeTransaction($convOrder, [
            'id' => 881,
            'uuid' => 'trx-conv-77',
            'subscription_id' => 77,
            'total' => 2900,
            'meta' => [
                'convert_to_system' => 'yes',
                Constants::META_ORDER_REFERENCE => '2417CONV0077',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($sysOrder, $convOrder);
        $this->seedTransactions($sysTx, $convTx);
        Subscription::seedRecords([$sysSub, $manualSub]);

        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417CONV0077',
            'Ds_Amount' => '2900',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'CNV77A',
            'Ds_MerchantData' => 'trx-conv-77',
            'Ds_Merchant_Identifier' => 'tok-conv-77',
            'Ds_Merchant_Cof_Txnid' => 'cof-conv-77',
            'Ds_ExpiryDate' => '1230',
        ], $settings);
        $convResp = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $convResp->statusCode);
        self::assertSame('system', $manualSub->collection_method);
        self::assertIsArray($manualSub->getMeta(Constants::META_STORED_CREDENTIAL, null));

        // 3. Plain manual subscription (without management_mode) skips COF tokenization at checkout.
        $plainManualOrder = $this->makeOrder(['id' => 582, 'total_amount' => 2900]);
        $plainManualSub = new Subscription([
            'id' => 78,
            'uuid' => 'sub-78',
            'status' => 'pending',
            'collection_method' => 'manual',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
        ]);
        $plainManualTx = $this->makeTransaction($plainManualOrder, [
            'id' => 882,
            'uuid' => 'trx-manual-78',
            'subscription_id' => 78,
            'total' => 2900,
        ]);
        $gateway->makePaymentFromPaymentInstance(new PaymentInstance($plainManualOrder, $plainManualTx, $plainManualSub));
        self::assertArrayNotHasKey('redsys_subscription_intent', $plainManualTx->meta);

        // 4. Ambiguous transport error in chargeRenewal() returns 'processing_timeout' (suppressing SystemChargeService auto-retry).
        $timeoutOrder = $this->makeOrder(['id' => 583, 'mode' => 'test', 'currency' => 'EUR', 'total_amount' => 2900]);
        $timeoutTx = $this->makeTransaction($timeoutOrder, [
            'id' => 883,
            'uuid' => 'trx-timeout-76',
            'subscription_id' => 76,
            'currency' => 'EUR',
            'total' => 2900,
        ]);
        $timeoutService = new RedsysMitRenewalService(
            new class implements RedsysRestClientInterface {
                public function send(RedsysRestRequest $request): RedsysRestHttpResponse
                {
                    throw new RedsysRestTransportException('Connection timed out');
                }
            }
        );
        add_filter('fchub_redsys/mit_renewal_service', static fn (): RedsysMitRenewalService => $timeoutService);
        $timeoutError = $gateway->chargeRenewal(new PaymentInstance($timeoutOrder, $timeoutTx, $sysSub), ['attempt' => 1]);
        self::assertInstanceOf(\WP_Error::class, $timeoutError);
        self::assertSame('processing_timeout', $timeoutError->get_error_code());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function signedMitResponse(
        RedsysRestConfiguration $config,
        array $payload,
        int $statusCode = 200
    ): RedsysRestHttpResponse {
        $encoded = RedsysMerchantParameters::encode($payload);
        $signature = (new RedsysRestSigner())->signResponse(
            $config->signatureKey(),
            $encoded,
            (string) $payload['Ds_Order']
        );

        return new RedsysRestHttpResponse($statusCode, json_encode([
            'Ds_SignatureVersion' => $config->signatureVersion(),
            'Ds_MerchantParameters' => $encoded,
            'Ds_Signature' => $signature,
        ], JSON_THROW_ON_ERROR));
    }

    private function makeActiveSubscription(int $id, string $uuid, string $amount, string $currency): Subscription
    {
        return new Subscription([
            'id' => $id,
            'uuid' => $uuid,
            'status' => 'active',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => (int) $amount,
            'currency' => $currency,
            'next_billing_date' => self::FUTURE_BILLING_DATE,
        ]);
    }

    private function makeRenewalContext(
        string $reference,
        string $orderReference,
        int $amount,
        string $currency,
        \FChubRedsys\Gateway\RedsysSettings $settings
    ): RedsysMitRenewalContext {
        return new RedsysMitRenewalContext(
            $reference,
            $orderReference,
            $amount,
            $currency,
            'Subscription renewal ' . $reference,
            1,
            'test',
            '999008881',
            '1',
            null,
            hash('sha256', $settings->getSignatureKeyForMode('test'))
        );
    }

    private function seedBoundCredential(
        Subscription $subscription,
        string $subscriptionReference,
        \FChubRedsys\Gateway\RedsysSettings $settings,
        string $token,
        string $cofTxnId
    ): void {
        $credential = new RedsysStoredCredential($token, $cofTxnId, '1229');
        $subscription->updateMeta(Constants::META_STORED_CREDENTIAL, $credential->toArrayForBinding([
            'scope' => 'subscription',
            'subscription_id' => (string) $subscription->id,
            'subscription_reference' => $subscriptionReference,
            'mode' => 'test',
            'merchant_code' => '999008881',
            'terminal' => '1',
            'signature_key_fingerprint' => hash('sha256', $settings->getSignatureKeyForMode('test')),
        ]));
    }
}
