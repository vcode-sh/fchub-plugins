<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Integration;

use FChubRedsys\Gateway\RedsysBrowserReturnController;
use FChubRedsys\Gateway\RedsysCheckoutService;
use FChubRedsys\Gateway\RedsysGateway;
use FChubRedsys\Gateway\RedsysHandoffController;
use FChubRedsys\Gateway\RedsysHandoffPageRenderer;
use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Redirect\RedsysRedirectVerifier;
use FChubRedsys\Support\Constants;
use FChubRedsys\Tests\Support\RedsysTestCase;
use FluentCart\App\Services\Payments\PaymentInstance;

final class CheckoutAndHandoffTest extends RedsysTestCase
{
    public function testGatewayAdvertisesFluentCart235FeaturesAndCheckoutScript(): void
    {
        $gateway = new RedsysGateway($this->makeSettings([
            'enable_refunds' => 'yes',
            'enable_recurring' => 'yes',
        ]));

        foreach (
            [
                'payment',
                'webhook',
                'custom_payment',
                'multi_currency',
                'manual_subscription',
                'refund',
                'subscriptions',
                'system_subscription',
            ] as $feature
        ) {
            self::assertTrue($gateway->has($feature), "Missing expected feature: {$feature}");
        }

        $scripts = $gateway->getEnqueueScriptSrc('no');
        self::assertCount(1, $scripts);
        self::assertStringEndsWith('assets/redsys-checkout.js', $scripts[0]['src']);
        self::assertSame('', $gateway->getCheckoutSkeleton());
        self::assertTrue($gateway->supportsSetupWithoutCharge());

        $oneTimeOnlyGateway = new RedsysGateway($this->makeSettings(['enable_recurring' => 'no']));
        self::assertFalse($oneTimeOnlyGateway->supportsSetupWithoutCharge());
    }

    public function testValidatePaymentMethodAndCurrencySupportEnforceActiveModeReadiness(): void
    {
        $incomplete = new RedsysGateway($this->makeSettings(['test_signature_key' => '']));
        $validation = $incomplete->validatePaymentMethod([]);

        self::assertFalse($validation['isValid']);
        self::assertNotEmpty($validation['reason'] ?? '');

        $ready = new RedsysGateway($this->makeSettings());
        self::assertTrue($ready->validatePaymentMethod([])['isValid']);

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test overrides stubbed currency.
        $GLOBALS['_fchub_redsys_test_currency'] = 'EUR';
        self::assertTrue($ready->isCurrencySupported());

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test overrides stubbed currency.
        $GLOBALS['_fchub_redsys_test_currency'] = 'BTC';
        self::assertFalse($ready->isCurrencySupported());
    }

    public function testMakePaymentPreparesLocalHandoffAndSignedPayloadWithLocaleTitularAndJpyScaling(): void
    {
        $order = $this->makeOrder([
            'id' => 201,
            'currency' => 'JPY',
            'total_amount' => 50000,
            'customer' => (object) [
                'first_name' => 'Jan',
                'last_name' => 'Kowalski',
            ],
        ]);
        $transaction = $this->makeTransaction($order, [
            'uuid' => 'trx-jpy-201',
            'currency' => 'JPY',
            'total' => 50000,
        ]);

        $settings = $this->makeSettings();
        $gateway = new RedsysGateway($settings);
        $paymentInstance = new PaymentInstance($order, $transaction);

        $response = $gateway->makePaymentFromPaymentInstance($paymentInstance);

        self::assertIsArray($response);
        self::assertSame('success', $response['status']);
        self::assertStringContainsString('fchub_redsys=handoff', $response['redirect_to']);
        self::assertStringContainsString('trx_hash=trx-jpy-201', $response['redirect_to']);

        $handoff = (new RedsysCheckoutService($settings))->buildHandoffPayload($order, $transaction);
        $decoded = RedsysMerchantParameters::decode($handoff['merchant_parameters']);

        self::assertSame(Constants::REDIRECT_TEST_URL, $handoff['action_url']);
        self::assertSame('392', $decoded['DS_MERCHANT_CURRENCY']);
        self::assertSame('500', $decoded['DS_MERCHANT_AMOUNT']);
        self::assertSame('Jan Kowalski', $decoded['DS_MERCHANT_TITULAR']);
        self::assertArrayHasKey('DS_MERCHANT_CONSUMERLANGUAGE', $decoded);
        self::assertTrue((new RedsysRedirectVerifier())->verify(
            $settings->getSignatureKey(),
            $handoff['merchant_parameters'],
            $handoff['signature']
        ));
    }

    public function testMakePaymentReturnsWpErrorForZeroAmountUnsupportedCurrencyOrMissingCredentials(): void
    {
        $order = $this->makeOrder();

        $zeroTx = $this->makeTransaction($order, ['total' => 0]);
        $zeroInstance = new PaymentInstance($order, $zeroTx);

        $zeroResult = (new RedsysGateway($this->makeSettings()))->makePaymentFromPaymentInstance($zeroInstance);
        self::assertInstanceOf(\WP_Error::class, $zeroResult);
        self::assertSame('redsys_invalid_amount', $zeroResult->get_error_code());

        $badCurrencyTx = $this->makeTransaction($order, ['currency' => 'BTC']);
        $badCurrencyInstance = new PaymentInstance($order, $badCurrencyTx);

        $currencyResult = (new RedsysGateway($this->makeSettings()))->makePaymentFromPaymentInstance($badCurrencyInstance);
        self::assertInstanceOf(\WP_Error::class, $currencyResult);
        self::assertSame('redsys_unsupported_currency', $currencyResult->get_error_code());

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test checks live mode customer-safe error.
        $GLOBALS['_fchub_redsys_test_order_mode'] = 'live';
        $unconfiguredInstance = new PaymentInstance($order, $this->makeTransaction($order));

        $configResult = (new RedsysGateway($this->makeSettings(['live_signature_key' => ''])))
            ->makePaymentFromPaymentInstance($unconfiguredInstance);
        self::assertInstanceOf(\WP_Error::class, $configResult);
        self::assertSame('redsys_not_configured', $configResult->get_error_code());
        self::assertStringNotContainsString('signature_key', $configResult->get_error_message());
    }

    public function testMakePaymentRotatesOrderReferenceOnRetryAfterFailedAttemptOrPriorHandoff(): void
    {
        $order = $this->makeOrder(['id' => 205]);
        $transaction = $this->makeTransaction($order, ['uuid' => 'trx-retry-205']);
        $gateway = new RedsysGateway($this->makeSettings());

        $instance = new PaymentInstance($order, $transaction);

        $gateway->makePaymentFromPaymentInstance($instance);
        $firstRef = (string) $transaction->meta[Constants::META_ORDER_REFERENCE];

        $transaction->status = 'failed';
        $transaction->meta[Constants::META_RESPONSE_CODE] = '0116';

        $gateway->makePaymentFromPaymentInstance($instance);
        $secondRef = (string) $transaction->meta[Constants::META_ORDER_REFERENCE];

        self::assertNotSame($firstRef, $secondRef);
        self::assertSame(1, $transaction->meta[Constants::META_ORDER_REFERENCE_ATTEMPT]);
    }

    public function testFreeTrialCofSubscriptionAllowsZeroAmountWhileStoreManagedOneTimeSkipsCof(): void
    {
        $order = $this->makeOrder(['id' => 206, 'total_amount' => 0]);
        $trialTx = $this->makeTransaction($order, ['uuid' => 'trx-trial-206', 'total' => 0]);
        $subscription = (object) ['subscription_id' => '66', 'reference' => 'sub-66'];
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $gateway = new RedsysGateway($settings);

        $trialInstance = new PaymentInstance($order, $trialTx, $subscription);

        $trialResult = $gateway->makePaymentFromPaymentInstance($trialInstance);
        self::assertIsArray($trialResult);

        $trialPayload = RedsysMerchantParameters::decode(
            (new RedsysCheckoutService($settings))->buildHandoffPayload($order, $trialTx)['merchant_parameters']
        );
        self::assertSame('0', $trialPayload['DS_MERCHANT_AMOUNT']);
        self::assertSame('REQUIRED', $trialPayload['DS_MERCHANT_IDENTIFIER']);
        self::assertSame('S', $trialPayload['DS_MERCHANT_COF_INI']);
        self::assertSame('R', $trialPayload['DS_MERCHANT_COF_TYPE']);

        // Store-managed subscription falls back to one-time payment without COF parameters.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test toggles store-managed flag.
        $GLOBALS['_fchub_redsys_test_charge_sub_as_onetime'] = true;
        $oneTimeTx = $this->makeTransaction($order, ['uuid' => 'trx-onetime-206', 'total' => 1450]);
        $oneTimeInstance = new PaymentInstance($order, $oneTimeTx, $subscription);

        $gateway->makePaymentFromPaymentInstance($oneTimeInstance);
        $oneTimePayload = RedsysMerchantParameters::decode(
            (new RedsysCheckoutService($settings))->buildHandoffPayload($order, $oneTimeTx)['merchant_parameters']
        );
        self::assertArrayNotHasKey('DS_MERCHANT_IDENTIFIER', $oneTimePayload);
    }

    public function testHandoffControllerAllowsRefreshWithoutBurningTokenAndRedirectsCompletedPayments(): void
    {
        $order = $this->makeOrder(['id' => 207, 'uuid' => 'ord-207']);
        $transaction = $this->makeTransaction($order, ['uuid' => 'trx-handoff-207']);
        $this->seedOrders($order);
        $this->seedTransactions($transaction);

        $settings = $this->makeSettings();
        $handoffUrl = (new RedsysCheckoutService($settings))->prepare($order, $transaction);
        parse_str((string) wp_parse_url($handoffUrl, PHP_URL_QUERY), $query);

        $controller = new RedsysHandoffController();
        $_GET = [
            Constants::QUERY_ACTION => Constants::ACTION_HANDOFF,
            'trx_hash' => (string) $query['trx_hash'],
            'handoff_token' => (string) $query['handoff_token'],
        ];

        $firstHtml = $controller->renderHtml(
            Constants::REDIRECT_TEST_URL,
            ['Ds_SignatureVersion' => Constants::SIGNATURE_VERSION]
        );
        self::assertStringContainsString('<form id="fchub-redsys-handoff"', $firstHtml);
        self::assertNotEmpty($transaction->meta[Constants::META_HANDOFF_TOKEN] ?? '');

        // Missing or wrong token is rejected with 403.
        $_GET['handoff_token'] = 'wrong-token';
        $die = $this->captureDie(static fn () => $controller->maybeRender());
        self::assertSame(403, $die->statusCode);

        // Completed transaction redirects straight to receipt even without retrying handoff.
        $transaction->status = 'succeeded';
        $_GET['handoff_token'] = (string) $query['handoff_token'];
        $redirect = $this->captureRedirect(static fn () => $controller->maybeRender());
        self::assertStringContainsString('trx-handoff-207', $redirect->location);
    }

    public function testHandoffReloadRotatesOrderReferenceAndPreservesSubscriptionIntentForCof(): void
    {
        $order = $this->makeOrder([
            'id' => 208,
            'uuid' => 'ord-208',
            'customer' => (object) [
                'full_name' => 'Tom &amp; Jerry',
            ],
        ]);
        $transaction = $this->makeTransaction($order, [
            'uuid' => 'trx-sub-reload-208',
            'total' => 2900,
        ]);
        $subscription = (object) ['subscription_id' => '68', 'reference' => 'sub-68'];
        $settings = $this->makeSettings([
            'enable_recurring' => 'yes',
            'test_merchant_code' => ' 999008881 ',
            'test_terminal' => ' 1 ',
        ]);

        self::assertNull($settings->get('nonexistent_setting_key'));
        self::assertSame('999008881', $settings->getMerchantCodeForMode('test'));
        self::assertSame('1', $settings->getTerminalForMode('test'));

        $service = new RedsysCheckoutService($settings);
        $service->prepare($order, $transaction, $subscription);

        // First handoff render keeps the prepared order reference and includes COF params.
        $firstHandoff = $service->buildHandoffPayload($order, $transaction);
        $firstDecoded = RedsysMerchantParameters::decode($firstHandoff['merchant_parameters']);
        self::assertSame('Tom & Jerry', $firstDecoded['DS_MERCHANT_TITULAR']);
        self::assertSame('REQUIRED', $firstDecoded['DS_MERCHANT_IDENTIFIER']);

        // Second handoff render (e.g. refresh after reaching Redsys) rotates Ds_Order to prevent SIS0051
        // while keeping COF parameters and updating stored subscription intent reference.
        $secondHandoff = $service->buildHandoffPayload($order, $transaction);
        $secondDecoded = RedsysMerchantParameters::decode($secondHandoff['merchant_parameters']);
        self::assertNotSame($firstHandoff['order_reference'], $secondHandoff['order_reference']);
        self::assertSame('REQUIRED', $secondDecoded['DS_MERCHANT_IDENTIFIER']);
        self::assertSame('S', $secondDecoded['DS_MERCHANT_COF_INI']);
        self::assertSame('R', $secondDecoded['DS_MERCHANT_COF_TYPE']);
        self::assertSame(
            $secondHandoff['order_reference'],
            $transaction->meta['redsys_subscription_intent']['redsys_order_reference'] ?? null
        );

        // Handoff HTML guards bfcache pageshow and exposes checkout return URL.
        $html = (new RedsysHandoffController())->renderHtml(
            $secondHandoff['action_url'],
            $secondHandoff['fields'],
            'https://shop.example.com/checkout/'
        );
        self::assertStringContainsString('pageshow', $html);
        self::assertStringContainsString('https://shop.example.com/checkout/', $html);
    }

    public function testSystemSubscriptionStillRequestsCofTokenizationInStoreManagedMode(): void
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test toggles store-managed mode.
        $GLOBALS['_fchub_redsys_test_charge_sub_as_onetime'] = true;

        $order = $this->makeOrder(['id' => 209, 'total_amount' => 0]);
        $systemTx = $this->makeTransaction($order, ['uuid' => 'trx-system-209', 'total' => 0]);
        $systemSub = (object) [
            'subscription_id' => '69',
            'reference' => 'sub-69',
            'collection_method' => 'system',
        ];
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $gateway = new RedsysGateway($settings);

        $result = $gateway->makePaymentFromPaymentInstance(new PaymentInstance($order, $systemTx, $systemSub));
        self::assertIsArray($result);

        $payload = RedsysMerchantParameters::decode(
            (new RedsysCheckoutService($settings))->buildHandoffPayload($order, $systemTx)['merchant_parameters']
        );
        self::assertSame('0', $payload['DS_MERCHANT_AMOUNT']);
        self::assertSame('REQUIRED', $payload['DS_MERCHANT_IDENTIFIER']);
        self::assertSame('S', $payload['DS_MERCHANT_COF_INI']);
        self::assertSame('R', $payload['DS_MERCHANT_COF_TYPE']);

        // Plain manual store-managed subscription still skips COF tokenization.
        $manualTx = $this->makeTransaction($order, ['uuid' => 'trx-manual-209', 'total' => 1900]);
        $manualSub = (object) [
            'subscription_id' => '70',
            'reference' => 'sub-70',
            'collection_method' => 'manual',
        ];
        $gateway->makePaymentFromPaymentInstance(new PaymentInstance($order, $manualTx, $manualSub));
        $manualPayload = RedsysMerchantParameters::decode(
            (new RedsysCheckoutService($settings))->buildHandoffPayload($order, $manualTx)['merchant_parameters']
        );
        self::assertArrayNotHasKey('DS_MERCHANT_IDENTIFIER', $manualPayload);
    }

    public function testValidatePaymentMethodEnforcesEnabledRecurringAndCredentialsForZeroPayment(): void
    {
        $inactive = new RedsysGateway($this->makeSettings(['is_active' => 'no', 'enable_recurring' => 'yes']));
        self::assertFalse($inactive->validatePaymentMethod(['isZeroPayment' => true])['isValid']);

        $noRecurring = new RedsysGateway($this->makeSettings(['enable_recurring' => 'no']));
        self::assertFalse($noRecurring->validatePaymentMethod(['isZeroPayment' => true])['isValid']);

        $incomplete = new RedsysGateway($this->makeSettings(['enable_recurring' => 'yes', 'test_signature_key' => '']));
        self::assertFalse($incomplete->validatePaymentMethod(['isZeroPayment' => true])['isValid']);

        $ready = new RedsysGateway($this->makeSettings(['enable_recurring' => 'yes']));
        self::assertTrue($ready->validatePaymentMethod(['isZeroPayment' => true])['isValid']);
    }

    public function testGatewayContractMetadataFieldsSanitizationAndCancelUrlFallback(): void
    {
        $gateway = new RedsysGateway($this->makeSettings(['enable_recurring' => 'yes']));

        self::assertSame(Constants::GATEWAY_SLUG, $gateway->webHookPaymentMethodName());
        self::assertSame('Redsys', $gateway->getConsentServiceName());

        $fields = $gateway->fields();
        self::assertArrayNotHasKey('checkout_label', $fields);
        self::assertArrayNotHasKey('checkout_instructions', $fields);
        self::assertArrayHasKey('enable_refunds', $fields);
        self::assertArrayHasKey('enable_recurring', $fields);

        $sanitized = RedsysGateway::beforeSettingsUpdate([
            'test_merchant_code' => '  999008881  ',
            'test_terminal' => ' 001 ',
            'test_signature_key' => " sq7HjrUOBfKmC576ILgskD5srU870gJ7 \n",
            'enable_refunds' => 'YES',
            'enable_recurring' => 'invalid',
        ], []);
        self::assertSame('999008881', $sanitized['test_merchant_code']);
        self::assertSame('001', $sanitized['test_terminal']);
        self::assertSame('sq7HjrUOBfKmC576ILgskD5srU870gJ7', $sanitized['test_signature_key']);
        self::assertSame('yes', $sanitized['enable_refunds']);
        self::assertSame('no', $sanitized['enable_recurring']);

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test simulates unset checkout page.
        $GLOBALS['_fchub_redsys_test_cancel_url'] = '';
        self::assertSame('https://shop.example.com/', RedsysGateway::getCancelUrl());
    }

    public function testLongUrlOkFallsBackToShortReturnOkRouteAndReconcilesSignedResponse(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 210, 'uuid' => 'ord-210']);
        $transaction = $this->makeTransaction($order, [
            'id' => 510,
            'uuid' => 'trx-long-url-210',
            'total' => 1450,
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($transaction);

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test simulates long receipt page URL exceeding Redsys 250-char limit.
        $GLOBALS['_fchub_redsys_test_success_url_base'] = 'https://shop.example.com/' . str_repeat('nested-receipt/', 16);

        $service = new RedsysCheckoutService($settings);
        $service->prepare($order, $transaction);
        $handoff = $service->buildHandoffPayload($order, $transaction);
        $decoded = RedsysMerchantParameters::decode($handoff['merchant_parameters']);

        self::assertLessThanOrEqual(250, strlen((string) $decoded['DS_MERCHANT_URLOK']));
        self::assertStringContainsString('fchub_redsys=return_ok', (string) $decoded['DS_MERCHANT_URLOK']);

        $signedOk = $this->signNotificationPayload([
            'Ds_Order' => $handoff['order_reference'],
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'OK210',
            'Ds_MerchantData' => 'trx-long-url-210',
        ], $settings);

        $_GET = array_merge([
            Constants::QUERY_ACTION => RedsysBrowserReturnController::ACTION_RETURN_OK,
            'trx_hash' => 'trx-long-url-210',
        ], $signedOk);

        $redirect = $this->captureRedirect(
            static fn () => (new RedsysBrowserReturnController(gateway: new RedsysGateway($settings)))->maybeRedirect()
        );
        self::assertSame('succeeded', $transaction->status);
        self::assertStringContainsString('trx_hash=trx-long-url-210', $redirect->location);
        self::assertStringNotContainsString('Ds_Signature', $redirect->location);

        // Overly long DS_MERCHANT_MERCHANTURL throws SIS0028 validation error before handoff.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test simulates >250-char callback URL.
        $GLOBALS['_fchub_redsys_test_listener_url'] = 'https://shop.example.com/'
            . str_repeat('segment/', 30)
            . '?fluent-cart=fct_payment_listener_ipn&method=redsys';
        $longCallbackTx = $this->makeTransaction($order, ['id' => 512, 'uuid' => 'trx-long-cb-210', 'total' => 1450]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SIS0028');
        $service->buildHandoffPayload($order, $longCallbackTx);
    }

    public function testHandoffPreservesOriginalTtlBlocksCanceledOrdersAndSanitizesReturnUrl(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 211, 'uuid' => 'ord-211']);
        $transaction = $this->makeTransaction($order, ['id' => 511, 'uuid' => 'trx-ttl-211']);
        $this->seedOrders($order);
        $this->seedTransactions($transaction);

        $service = new RedsysCheckoutService($settings);
        $handoffUrl = $service->prepare($order, $transaction);
        $originalIssuedAt = gmdate('c', time() - 300);
        $transaction->meta[Constants::META_HANDOFF_AT] = $originalIssuedAt;
        $order->config[Constants::CONFIG_HANDOFF_AT] = $originalIssuedAt;

        // Rendering the handoff payload must preserve original issuance timestamp so TTL is not extended indefinitely.
        $service->buildHandoffPayload($order, $transaction);
        self::assertSame($originalIssuedAt, $transaction->meta[Constants::META_HANDOFF_AT]);

        // Canceled order must be blocked at handoff controller.
        $order->status = 'canceled';
        parse_str((string) wp_parse_url($handoffUrl, PHP_URL_QUERY), $query);
        $_GET = [
            Constants::QUERY_ACTION => Constants::ACTION_HANDOFF,
            'trx_hash' => (string) $query['trx_hash'],
            'handoff_token' => (string) $query['handoff_token'],
        ];
        $die = $this->captureDie(static fn () => (new RedsysHandoffController())->maybeRender());
        self::assertSame(403, $die->statusCode);

        // Non-HTTP return URLs (e.g. javascript:) must be dropped by handoff renderer.
        $renderer = new RedsysHandoffPageRenderer();
        $html = $renderer->render(
            Constants::REDIRECT_TEST_URL,
            ['Ds_SignatureVersion' => Constants::SIGNATURE_VERSION],
            'javascript:alert(1)'
        );
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringContainsString('var returnUrl=""', $html);
    }
}
