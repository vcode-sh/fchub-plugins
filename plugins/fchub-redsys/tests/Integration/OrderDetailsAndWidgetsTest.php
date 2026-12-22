<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Integration;

use FChubRedsys\Gateway\RedsysDiagnosticsRedactor;
use FChubRedsys\Gateway\RedsysGatewayDiagnosticsPresenter;
use FChubRedsys\Gateway\RedsysOrderDetailsHooks;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Support\Constants;
use FChubRedsys\Tests\Support\RedsysTestCase;

final class OrderDetailsAndWidgetsTest extends RedsysTestCase
{
    public function testAdminWidgetShowsHumanReadableDetailsHidesSecretsAndAllowsRefundWithoutAuthCode(): void
    {
        $order = $this->makeOrder([
            'id' => 901,
            'config' => [
                Constants::CONFIG_GATEWAY_CONTEXT => [
                    'order_reference' => '2417A91C4D2F',
                    'payment_mode' => 'test',
                    'merchant_code' => '263100000',
                    'terminal' => '94',
                    'response_code' => '0000',
                    'card_number_masked' => '4111111111110003',
                    'card_last4' => '0003',
                    'gateway_date' => '2026-04-22',
                ],
            ],
        ]);
        $tx = $this->makeTransaction($order, [
            'id' => 9901,
            'payment_method' => Constants::GATEWAY_SLUG,
            'status' => 'succeeded',
            'transaction_type' => 'charge',
            'meta' => [
                Constants::META_GATEWAY_CONTEXT => [
                    'order_reference' => '2417A91C4D2F',
                    'payment_mode' => 'test',
                    'merchant_code' => '263100000',
                    'terminal' => '94',
                    'response_code' => '0000',
                    'card_number_masked' => '4111111111110003',
                    'card_last4' => '0003',
                    'gateway_date' => '2026-04-22',
                ],
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);

        $hooks = new RedsysOrderDetailsHooks();
        $adminOrder = $hooks->extendAdminOrder([
            'id' => 901,
            'payment_method' => Constants::GATEWAY_SLUG,
        ]);
        $widgets = $hooks->extendAdminWidgets([], $order);

        self::assertTrue($adminOrder['redsys']['refund']['ready']);
        self::assertSame('', $adminOrder['redsys']['refund']['block_reason']);
        self::assertSame('**** 0003', $adminOrder['redsys']['operation']['card_display']);
        self::assertCount(1, $widgets);
        self::assertStringContainsString('Order reference and date', $widgets[0]['content']);
        self::assertStringNotContainsString('order+transaction_date', $widgets[0]['content']);
        self::assertStringNotContainsString('4111111111110003', $widgets[0]['content']);
        self::assertStringNotContainsString('MIT readiness', $widgets[0]['content']);
    }

    public function testCustomerSectionHidesInternalMerchantDetailsAndOmitsStoredCardRowOnOneTimeOrders(): void
    {
        $hooks = new RedsysOrderDetailsHooks();

        // One-time order.
        $oneTimeOrder = $this->makeOrder([
            'id' => 902,
            'config' => [
                Constants::CONFIG_GATEWAY_CONTEXT => [
                    'order_reference' => '2417A91C4D30',
                    'payment_mode' => 'test',
                    'merchant_code' => '263100000',
                    'terminal' => '94',
                    'response_code' => '0000',
                    'authorisation_code' => 'A1B2C3',
                    'card_last4' => '0003',
                    'secure_payment' => '1',
                ],
            ],
        ]);
        $oneTimeTx = $this->makeTransaction($oneTimeOrder, [
            'id' => 9902,
            'payment_method' => Constants::GATEWAY_SLUG,
            'status' => 'succeeded',
            'transaction_type' => 'charge',
            'meta' => [
                Constants::META_GATEWAY_CONTEXT => $oneTimeOrder->config[Constants::CONFIG_GATEWAY_CONTEXT],
            ],
        ]);
        $this->seedTransactions($oneTimeTx);

        $oneTimeSections = $hooks->extendCustomerSections([], ['order' => $oneTimeOrder]);
        self::assertStringContainsString('**** 0003', $oneTimeSections['after_transactions']);
        self::assertStringNotContainsString('263100000', $oneTimeSections['after_transactions']);
        self::assertStringNotContainsString('A1B2C3', $oneTimeSections['after_transactions']);
        self::assertStringNotContainsString('Stored payment reference', $oneTimeSections['after_transactions']);

        // Subscription order with stored credential.
        $subOrder = $this->makeOrder([
            'id' => 903,
            'config' => [
                Constants::CONFIG_GATEWAY_CONTEXT => $oneTimeOrder->config[Constants::CONFIG_GATEWAY_CONTEXT],
                'redsys_subscription_intent' => [
                    RedsysSubscriptionTokenizationIntent::META_PHASE => 'cof_initial',
                    RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_REFERENCE => 'sub-903',
                    RedsysSubscriptionTokenizationIntent::META_RENEWAL_CHANNEL => 'rest_mit',
                ],
            ],
        ]);
        $subTx = $this->makeTransaction($subOrder, [
            'id' => 9903,
            'payment_method' => Constants::GATEWAY_SLUG,
            'status' => 'succeeded',
            'transaction_type' => 'charge',
            'meta' => [
                Constants::META_GATEWAY_CONTEXT => $oneTimeOrder->config[Constants::CONFIG_GATEWAY_CONTEXT],
                Constants::META_STORED_CREDENTIAL => (new RedsysStoredCredential('tok-903', 'cof-903', '1229'))->toArray(),
            ],
        ]);
        $this->seedTransactions($subTx);

        $subSections = $hooks->extendCustomerSections([], ['order' => $subOrder]);
        $subWidgets = $hooks->extendAdminWidgets([], $subOrder);

        self::assertStringContainsString('Stored payment reference', $subSections['after_transactions']);
        self::assertStringContainsString('MIT readiness', $subWidgets[0]['content']);
    }

    public function testOrderDetailsPrefersSucceededChargeOverLaterFailedAttemptAndPresenterIgnoresNonScalarDiagnostics(): void
    {
        $order = $this->makeOrder(['id' => 904]);
        $succeededTx = $this->makeTransaction($order, [
            'id' => 9904,
            'payment_method' => Constants::GATEWAY_SLUG,
            'status' => 'succeeded',
            'transaction_type' => 'charge',
            'meta' => [
                Constants::META_GATEWAY_CONTEXT => [
                    'order_reference' => '2417GOOD9904',
                    'payment_mode' => 'test',
                    'merchant_code' => '263100000',
                    'terminal' => '94',
                    'response_code' => '0000',
                ],
            ],
        ]);
        $laterFailedTx = $this->makeTransaction($order, [
            'id' => 9905,
            'payment_method' => Constants::GATEWAY_SLUG,
            'status' => 'failed',
            'transaction_type' => 'charge',
            'meta' => [
                Constants::META_GATEWAY_CONTEXT => [
                    'order_reference' => '2417FAIL9905',
                    'payment_mode' => 'test',
                    'merchant_code' => '263100000',
                    'terminal' => '94',
                    'response_code' => '0116',
                ],
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($succeededTx, $laterFailedTx);

        $hooks = new RedsysOrderDetailsHooks();
        $adminOrder = $hooks->extendAdminOrder([
            'id' => 904,
            'payment_method' => Constants::GATEWAY_SLUG,
        ]);

        self::assertSame('2417GOOD9904', $adminOrder['redsys']['operation']['order_reference']);
        self::assertSame('0000', $adminOrder['redsys']['operation']['response_code']);

        $described = RedsysGatewayDiagnosticsPresenter::describe('https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys', [
            'latest_notification' => [
                'status' => ['unexpected' => 'array'],
                'summary' => 'Authorised',
            ],
            'latest_error' => [
                'code' => ['nested'],
                'message' => 'Recovered cleanly',
            ],
        ]);

        self::assertSame('Authorised', $described['latest_notification']);
        self::assertSame('Recovered cleanly', $described['latest_error']);
    }

    public function testAdminWidgetsSupportWidgetsControllerArrayPayloadNullSafelyAndEscapeHtml(): void
    {
        $order = $this->makeOrder([
            'id' => 905,
            'config' => [
                Constants::CONFIG_GATEWAY_CONTEXT => [
                    'order_reference' => '2417XSS00905',
                    'payment_mode' => 'test',
                    'merchant_code' => '263100000',
                    'terminal' => '94',
                    'response_code' => '0000',
                    'processed_pay_method' => '<img src=x onerror=alert(1)>',
                ],
            ],
        ]);
        $pendingTx = $this->makeTransaction($order, [
            'id' => 9906,
            'payment_method' => Constants::GATEWAY_SLUG,
            'status' => 'pending',
            'transaction_type' => 'charge',
            'total' => 2500,
            'meta' => [
                Constants::META_GATEWAY_CONTEXT => $order->config[Constants::CONFIG_GATEWAY_CONTEXT],
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($pendingTx);

        $hooks = new RedsysOrderDetailsHooks();

        // WidgetsController passes an array containing 'order' and 'order_id'.
        $fromArray = $hooks->extendAdminWidgets([], ['order_id' => 905, 'order' => $order]);
        self::assertCount(1, $fromArray);
        self::assertSame('Gateway context and readiness', $fromArray[0]['subtitle']);
        self::assertStringNotContainsString('<img', $fromArray[0]['content']);
        self::assertStringContainsString('Blocked', $fromArray[0]['content']);

        // Lookup by order_id when only ID is supplied.
        $fromIdOnly = $hooks->extendAdminWidgets([], ['order_id' => 905]);
        self::assertCount(1, $fromIdOnly);

        // Null order (e.g. OrderResource::find miss) returns widgets cleanly without TypeError.
        self::assertSame([], $hooks->extendAdminWidgets([], null));
    }

    public function testDiagnosticsRedactorRedactsCofTokensCvvAndAuthorisationCodesInArraysAndText(): void
    {
        $redactor = new RedsysDiagnosticsRedactor();

        $redactedArray = $redactor->redact([
            'redsys_merchant_identifier' => 'cof-secret-token',
            'redsys_cof_txnid' => 'cof-txnid-secret',
            'redsys_stored_credential' => ['ciphertext' => 'abc'],
            'Ds_AuthorisationCode' => 'A1B2C3',
            'Ds_Cvv2' => '987',
            'safe' => 'EUR',
        ]);

        self::assertSame('[redacted]', $redactedArray['redsys_merchant_identifier']);
        self::assertSame('[redacted]', $redactedArray['redsys_cof_txnid']);
        self::assertSame('[redacted]', $redactedArray['redsys_stored_credential']);
        self::assertSame('[redacted]', $redactedArray['Ds_AuthorisationCode']);
        self::assertSame('[redacted]', $redactedArray['Ds_Cvv2']);
        self::assertSame('EUR', $redactedArray['safe']);

        $redactedText = $redactor->redactText(
            'https://example.com/?Ds_Merchant_Identifier=cof-tok-99&Ds_Merchant_Cof_Txnid=txnid-88&Ds_AuthorisationCode=A1B2C3&cvv2=777&trx_hash=keep-me'
        );

        self::assertStringNotContainsString('cof-tok-99', $redactedText);
        self::assertStringNotContainsString('txnid-88', $redactedText);
        self::assertStringNotContainsString('A1B2C3', $redactedText);
        self::assertStringNotContainsString('777', $redactedText);
        self::assertStringContainsString('trx_hash=keep-me', $redactedText);
    }
}
