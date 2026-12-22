<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Integration;

use FChubRedsys\Gateway\RedsysBrowserReturnController;
use FChubRedsys\Gateway\RedsysCheckoutNoticeHooks;
use FChubRedsys\Gateway\RedsysGateway;
use FChubRedsys\Gateway\RedsysReceiptRedirectController;
use FChubRedsys\Gateway\RedsysReceiptRedirectUrlBuilder;
use FChubRedsys\Support\Constants;
use FChubRedsys\Tests\Support\RedsysTestCase;
use FluentCart\App\Models\Cart;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\Payments\PaymentInstance;

final class IpnAndBrowserReturnTest extends RedsysTestCase
{
    public function testHandleIpnAuthorisesPaymentScalesJpyAndAcceptsLeadingZeroStrippedCurrency(): void
    {
        $settings = $this->makeSettings();
        $jpyOrder = $this->makeOrder(['id' => 301, 'currency' => 'JPY', 'total_amount' => 50000]);
        $jpyTx = $this->makeTransaction($jpyOrder, [
            'id' => 601,
            'uuid' => 'trx-ipn-jpy',
            'currency' => 'JPY',
            'total' => 50000,
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D2F',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($jpyOrder);
        $this->seedTransactions($jpyTx);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D2F',
            'Ds_Amount' => '500',
            'Ds_Currency' => '392',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'A1B2C3',
            'Ds_MerchantData' => 'trx-ipn-jpy',
        ], $settings);

        $response = $this->captureJsonResponse(static fn () => (new RedsysGateway($settings))->handleIPN());

        self::assertSame(200, $response->statusCode);
        self::assertSame('OK', $response->payload['status']);
        self::assertSame('succeeded', $jpyTx->status);
        self::assertSame(50000, $GLOBALS['_fchub_redsys_gateway_updates'][0]['transaction_data']['total']);

        // AUD with Redsys returning "36" instead of "036".
        $audOrder = $this->makeOrder(['id' => 302, 'currency' => 'AUD', 'total_amount' => 1450]);
        $audTx = $this->makeTransaction($audOrder, [
            'id' => 602,
            'uuid' => 'trx-ipn-aud',
            'currency' => 'AUD',
            'total' => 1450,
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D30',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($audOrder);
        $this->seedTransactions($audTx);

        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D30',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '36',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '998877',
            'Ds_MerchantData' => 'trx-ipn-aud',
        ], $settings);

        $audResponse = $this->captureJsonResponse(static fn () => (new RedsysGateway($settings))->handleIPN());
        self::assertSame(200, $audResponse->statusCode);
        self::assertSame('OK', $audResponse->payload['status']);
    }

    public function testHandleIpnRejectsNonPostForgedSignatureAmountCurrencyAndMerchantMismatches(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 303]);
        $tx = $this->makeTransaction($order, [
            'uuid' => 'trx-sec-303',
            'total' => 1450,
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D31',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        $gateway = new RedsysGateway($settings);

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $methodError = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(405, $methodError->statusCode);

        $_SERVER['REQUEST_METHOD'] = 'POST';

        // Tampered signature.
        $forged = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D31',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_MerchantData' => 'trx-sec-303',
        ], $settings);
        $forged['Ds_Signature'] .= 'tampered';
        $_POST = $forged;
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);

        // Wrong amount.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D31',
            'Ds_Amount' => '100',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_MerchantData' => 'trx-sec-303',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);

        // Wrong currency.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D31',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '840',
            'Ds_Response' => '0000',
            'Ds_MerchantData' => 'trx-sec-303',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);

        // Wrong transaction type (refund type "3" on payment IPN).
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D31',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_TransactionType' => '3',
            'Ds_MerchantData' => 'trx-sec-303',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);

        self::assertSame('pending', $tx->status);
    }

    public function testHandleIpnDeclineMarksFailedWithoutStoringCredentialAndIdempotencyRejectsConflicts(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 304]);
        $tx = $this->makeTransaction($order, [
            'uuid' => 'trx-decline-304',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D32',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        $gateway = new RedsysGateway($settings);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D32',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0116',
            'Ds_Merchant_Identifier' => 'should-not-persist',
            'Ds_MerchantData' => 'trx-decline-304',
        ], $settings);

        $declined = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $declined->statusCode);
        self::assertSame('KO', $declined->payload['status']);
        self::assertSame('failed', $tx->status);
        self::assertArrayNotHasKey(Constants::META_STORED_CREDENTIAL, $tx->meta);
        self::assertStringContainsString('Insufficient funds', (string) ($tx->meta[Constants::META_FAILURE_REASON] ?? ''));

        // Now mark succeeded and verify safe duplicate vs conflicting duplicate.
        $authPayload = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D32',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '123456',
            'Ds_MerchantData' => 'trx-decline-304',
        ], $settings);
        $_POST = $authPayload;
        self::assertSame('OK', $this->captureJsonResponse(static fn () => $gateway->handleIPN())->payload['status']);

        // Identical replay is safe and idempotent.
        $_POST = $authPayload;
        self::assertSame('OK', $this->captureJsonResponse(static fn () => $gateway->handleIPN())->payload['status']);
        self::assertCount(1, $GLOBALS['_fchub_redsys_gateway_updates']);

        // Conflicting duplicate (different auth code) is rejected.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D32',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '999999',
            'Ds_MerchantData' => 'trx-decline-304',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);
    }

    public function testKoBrowserReturnAttachesHumanErrorNoticeToCartAndRedirectsBackToCheckout(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 305, 'uuid' => 'ord-305']);
        $tx = $this->makeTransaction($order, [
            'uuid' => 'trx-ko-305',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D33',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $cart = new Cart([
            'order_id' => 305,
            'cart_hash' => 'cart-hash-305',
            'cart_group' => 'instant',
            'checkout_data' => [
                'payment_method' => Constants::GATEWAY_SLUG,
                'form_data' => [
                    '_fct_pay_method' => Constants::GATEWAY_SLUG,
                    'billing_email' => 'buyer@example.com',
                ],
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        Cart::seedRecords([$cart]);

        $updatedCartEvents = [];
        add_action('fluent_cart/cart/cart_data_items_updated', static function (array $payload) use (&$updatedCartEvents): void {
            $updatedCartEvents[] = $payload;
        });

        $signedKo = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D33',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '9915',
            'Ds_MerchantData' => 'trx-ko-305',
        ], $settings);

        $_GET = array_merge([
            Constants::QUERY_ACTION => Constants::ACTION_RETURN_KO,
            'trx_hash' => 'trx-ko-305',
        ], $signedKo);

        $redirect = $this->captureRedirect(
            static fn () => (new RedsysBrowserReturnController(gateway: new RedsysGateway($settings)))->maybeRedirect()
        );

        self::assertSame('failed', $tx->status);
        self::assertStringContainsString('https://shop.example.com/checkout/', $redirect->location);
        self::assertStringContainsString('fct_cart_hash=cart-hash-305', $redirect->location);
        self::assertArrayNotHasKey('payment_method', $cart->checkout_data);
        self::assertArrayNotHasKey('_fct_pay_method', $cart->checkout_data['form_data']);
        self::assertSame('buyer@example.com', $cart->checkout_data['form_data']['billing_email']);
        self::assertCount(1, $updatedCartEvents);
        self::assertSame('payment_failed_return', $updatedCartEvents[0]['scope'] ?? null);
        self::assertNotEmpty($cart->checkout_data['__checkout_error_notices'] ?? []);
        self::assertStringContainsString(
            'cancelled',
            (string) ($cart->checkout_data['__checkout_error_notices'][0] ?? '')
        );

        $noticeHooks = new RedsysCheckoutNoticeHooks();
        $renderedNotices = $noticeHooks->appendFailureNotice([], ['cart' => $cart]);
        self::assertCount(1, $renderedNotices);
        self::assertSame('error', $renderedNotices[0]['type']);
        self::assertStringContainsString('cancelled', (string) $renderedNotices[0]['content']);
        self::assertStringContainsString('choose another payment method', (string) $renderedNotices[0]['content']);

        // Notice is consumed once and does not repeat on subsequent renders.
        self::assertSame([], $noticeHooks->appendFailureNotice([], ['cart' => $cart]));
        self::assertArrayNotHasKey(Constants::META_PENDING_RETURN_NOTICE, $tx->meta);
    }

    public function testKoBrowserReturnFallsBackToCustomCheckoutRetryLinkAndSurfacesNoticeOnFreshCart(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder([
            'id' => 307,
            'uuid' => 'ord-retry-307',
            'status' => 'on-hold',
            'payment_status' => 'pending',
        ]);
        $tx = $this->makeTransaction($order, [
            'id' => 608,
            'uuid' => 'trx-ko-307',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D37',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $completedCart = new Cart([
            'order_id' => 307,
            'cart_hash' => 'cart-completed-307',
            'cart_group' => 'instant',
            'stage' => 'completed',
            'checkout_data' => [],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        Cart::seedRecords([$completedCart]);

        $signedKo = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D37',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0180',
            'Ds_MerchantData' => 'trx-ko-307',
        ], $settings);

        $_GET = array_merge([
            Constants::QUERY_ACTION => Constants::ACTION_RETURN_KO,
            'trx_hash' => 'trx-ko-307',
        ], $signedKo);

        $redirect = $this->captureRedirect(
            static fn () => (new RedsysBrowserReturnController(gateway: new RedsysGateway($settings)))->maybeRedirect()
        );

        self::assertSame('failed', $tx->status);
        self::assertStringContainsString('fluent-cart=custom_checkout', $redirect->location);
        self::assertStringContainsString('order_hash=ord-retry-307', $redirect->location);
        self::assertStringNotContainsString('/account/order/', $redirect->location);

        // Fresh custom checkout cart created by FluentCart for the same order receives the failure notice.
        $freshRetryCart = new Cart([
            'order_id' => 307,
            'cart_hash' => 'custom-retry-cart-307',
            'cart_group' => 'instant',
            'checkout_data' => ['custom_checkout' => 'yes'],
        ]);

        $noticeHooks = new RedsysCheckoutNoticeHooks();
        $notices = $noticeHooks->appendFailureNotice([], ['cart' => $freshRetryCart]);
        self::assertCount(1, $notices);
        self::assertStringContainsString('not supported', (string) $notices[0]['content']);
        self::assertStringContainsString('choose another payment method', (string) $notices[0]['content']);
        self::assertSame([], $noticeHooks->appendFailureNotice([], ['cart' => $freshRetryCart]));
    }

    public function testKoBrowserReturnRedirectsToReceiptWhenPaymentAlreadySucceeded(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder([
            'id' => 308,
            'uuid' => 'ord-paid-308',
            'status' => 'processing',
            'payment_status' => 'paid',
        ]);
        $tx = $this->makeTransaction($order, [
            'id' => 609,
            'uuid' => 'trx-paid-308',
            'status' => 'succeeded',
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);

        $_GET = [
            Constants::QUERY_ACTION => Constants::ACTION_RETURN_KO,
            'trx_hash' => 'trx-paid-308',
        ];

        $redirect = $this->captureRedirect(
            static fn () => (new RedsysBrowserReturnController(gateway: new RedsysGateway($settings)))->maybeRedirect()
        );

        self::assertStringContainsString('/receipt/', $redirect->location);
        self::assertStringContainsString('trx_hash=trx-paid-308', $redirect->location);
    }

    public function testReceiptRedirectControllerReconcilesSignedBrowserReturnWhenIpnWasDelayed(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 306, 'uuid' => 'ord-306']);
        $tx = $this->makeTransaction($order, [
            'uuid' => 'trx-recovery-306',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D34',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);

        $signedOk = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D34',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '123456',
            'Ds_MerchantData' => 'trx-recovery-306',
        ], $settings);

        $_GET = array_merge([
            'method' => Constants::GATEWAY_SLUG,
            'trx_hash' => 'trx-recovery-306',
            'fct_redirect' => 'yes',
        ], $signedOk);

        $reconciled = (new RedsysGateway($settings))->reconcileBrowserReturn($_GET, 'trx-recovery-306');
        self::assertTrue($reconciled);
        self::assertSame('succeeded', $tx->status);

        // Unrelated or forged browser return does not mutate a pending transaction.
        $pendingTx = $this->makeTransaction($order, [
            'id' => 607,
            'uuid' => 'trx-forged-306',
            'meta' => [Constants::META_ORDER_REFERENCE => '2417A91C4D35'],
        ]);
        $this->seedTransactions($tx, $pendingTx);
        $forged = $signedOk;
        $forged['Ds_Signature'] = 'invalid';

        self::assertFalse((new RedsysGateway($settings))->reconcileBrowserReturn($forged, 'trx-forged-306'));
        self::assertSame('pending', $pendingTx->status);

        // Receipt redirect controller cleanly ignores unrelated query parameters.
        $_GET = ['page' => 'shop'];
        (new RedsysReceiptRedirectController(gateway: new RedsysGateway($settings)))->maybeRedirect();
        self::assertArrayNotHasKey('_fchub_redsys_last_redirect', $GLOBALS);
    }

    public function testHandleIpnAcknowledgesPartialRefundWithoutDowngradingOrDoublePayingAndDecodesPercentDates(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder([
            'id' => 309,
            'status' => 'processing',
            'payment_status' => 'paid',
        ]);
        $tx = $this->makeTransaction($order, [
            'id' => 610,
            'uuid' => 'trx-refund-ipn-309',
            'status' => 'succeeded',
            'total' => 2500,
            'vendor_charge_id' => '2417A91C4D39',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D39',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                Constants::META_RESPONSE_CODE => '0000',
                Constants::META_AUTH_CODE => '112233',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        $gateway = new RedsysGateway($settings);

        $_SERVER['REQUEST_METHOD'] = 'POST';

        // Partial refund IPN (Ds_TransactionType=3, Ds_Response=0900) without Ds_MerchantData.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D39',
            'Ds_Amount' => '1000',
            'Ds_Currency' => '978',
            'Ds_Response' => '0900',
            'Ds_TransactionType' => '3',
        ], $settings);

        $refundOk = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $refundOk->statusCode);
        self::assertSame('OK', $refundOk->payload['status']);
        self::assertSame('succeeded', $tx->status);
        self::assertSame('0000', $tx->meta[Constants::META_RESPONSE_CODE]);
        self::assertCount(0, $GLOBALS['_fchub_redsys_gateway_updates']);

        // Declined refund IPN (Ds_TransactionType=3, Ds_Response=0950) does not mark charge failed.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D39',
            'Ds_Amount' => '1000',
            'Ds_Currency' => '978',
            'Ds_Response' => '0950',
            'Ds_TransactionType' => '3',
        ], $settings);

        $refundKo = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $refundKo->statusCode);
        self::assertSame('KO', $refundKo->payload['status']);
        self::assertSame('succeeded', $tx->status);

        // Percent-encoded Ds_Date / Ds_Hour in authorisation IPN are decoded and normalised cleanly.
        $dateOrder = $this->makeOrder(['id' => 310]);
        $dateTx = $this->makeTransaction($dateOrder, [
            'id' => 611,
            'uuid' => 'trx-date-310',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D40',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($dateOrder);
        $this->seedTransactions($dateTx);

        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417A91C4D40',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_Date' => '22%2F04%2F2026',
            'Ds_Hour' => '14%3A35',
            'Ds_MerchantData' => 'trx-date-310',
        ], $settings);

        $dateResponse = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $dateResponse->statusCode);
        self::assertSame('2026-04-22', $dateTx->meta[Constants::META_GATEWAY_CONTEXT]['gateway_date']);
        self::assertSame('14:35', $dateTx->meta[Constants::META_GATEWAY_CONTEXT]['gateway_time']);
        self::assertSame('22/04/2026', $dateTx->meta[Constants::META_NOTIFICATION_SNAPSHOT]['Ds_Date']);
    }

    public function testLateDeclinedIpnOnAlreadyPaidOrderDoesNotDowngradeOrderOrOverwritePaidAuditContext(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder([
            'id' => 311,
            'status' => 'processing',
            'payment_status' => 'paid',
            'config' => [
                Constants::CONFIG_ORDER_REFERENCE => '2417PAID0002',
                Constants::CONFIG_TRANSACTION_UUID => 'trx-paid-311',
                Constants::CONFIG_GATEWAY_CONTEXT => [
                    'order_reference' => '2417PAID0002',
                    'response_code' => '0000',
                ],
                Constants::CONFIG_NOTIFICATION_SNAPSHOT => [
                    'Ds_Order' => '2417PAID0002',
                    'Ds_Response' => '0000',
                ],
            ],
        ]);
        $abandonedTx = $this->makeTransaction($order, [
            'id' => 612,
            'uuid' => 'trx-old-311',
            'status' => 'pending',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417OLD00001',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $paidTx = $this->makeTransaction($order, [
            'id' => 613,
            'uuid' => 'trx-paid-311',
            'status' => 'succeeded',
            'vendor_charge_id' => '2417PAID0002',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417PAID0002',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                Constants::META_RESPONSE_CODE => '0000',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($abandonedTx, $paidTx);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417OLD00001',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '9915',
            'Ds_MerchantData' => 'trx-old-311',
        ], $settings);

        $response = $this->captureJsonResponse(static fn () => (new RedsysGateway($settings))->handleIPN());

        self::assertSame(200, $response->statusCode);
        self::assertSame('KO', $response->payload['status']);
        self::assertSame('failed', $abandonedTx->status);
        self::assertSame('succeeded', $paidTx->status);
        self::assertSame('paid', $order->payment_status);
        self::assertSame('processing', $order->status);
        self::assertSame('2417PAID0002', $order->config[Constants::CONFIG_GATEWAY_CONTEXT]['order_reference']);
        self::assertSame('0000', $order->config[Constants::CONFIG_NOTIFICATION_SNAPSHOT]['Ds_Response']);
    }

    public function testSubscriptionOkBrowserReturnWithoutTokenDefersActivationUntilIpnDeliversCofCredential(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $order = $this->makeOrder(['id' => 312, 'uuid' => 'ord-312']);
        $tx = $this->makeTransaction($order, [
            'id' => 614,
            'uuid' => 'trx-sub-race-312',
            'subscription_id' => 72,
            'total' => 2900,
        ]);
        $subscription = new Subscription([
            'id' => 72,
            'uuid' => 'sub-72',
            'parent_order_id' => 312,
            'status' => 'intended',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
            'next_billing_date' => '2099-06-01 00:00:00',
            'order' => $order,
            'latest_transaction' => $tx,
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        Subscription::seedRecords([$subscription]);

        $gateway = new RedsysGateway($settings);
        $gateway->makePaymentFromPaymentInstance(new PaymentInstance($order, $tx, $subscription));
        $orderRef = (string) $tx->meta[Constants::META_ORDER_REFERENCE];

        // 1. Browser URLOK arrives first WITHOUT Ds_Merchant_Identifier / Ds_Merchant_Cof_Txnid.
        $signedOk = $this->signNotificationPayload([
            'Ds_Order' => $orderRef,
            'Ds_Amount' => '2900',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '654321',
            'Ds_MerchantData' => 'trx-sub-race-312',
        ], $settings);

        self::assertTrue($gateway->reconcileBrowserReturn($signedOk, 'trx-sub-race-312'));
        self::assertSame('succeeded', $tx->status);
        self::assertSame('yes', $tx->meta['redsys_deferred_stored_credential'] ?? null);
        // Must remain intended (not downgraded to manual!) while waiting for IPN COF token.
        self::assertSame('intended', $subscription->status);
        self::assertNotSame('manual', $subscription->collection_method ?? '');

        // 2. Server-to-server IPN arrives carrying Ds_Merchant_Identifier + Ds_Merchant_Cof_Txnid.
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => $orderRef,
            'Ds_Amount' => '2900',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '654321',
            'Ds_MerchantData' => 'trx-sub-race-312',
            'Ds_Merchant_Identifier' => 'cof-token-72',
            'Ds_Merchant_Cof_Txnid' => 'cof-txnid-72',
            'Ds_ExpiryDate' => '1229',
        ], $settings);

        $ipnResponse = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $ipnResponse->statusCode);
        self::assertSame('OK', $ipnResponse->payload['status']);
        self::assertSame('active', $subscription->status);
        self::assertArrayHasKey(Constants::META_STORED_CREDENTIAL, $tx->meta);
        self::assertArrayNotHasKey('redsys_deferred_stored_credential', $tx->meta);
    }

    public function testReceiptRedirectUrlBuilderDoesNotDoublePrefixSubdirectoryInstalls(): void
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Test simulates subdirectory site_url.
        $GLOBALS['_fchub_redsys_test_site_url'] = 'https://shop.example.com/shop';

        $builder = new RedsysReceiptRedirectUrlBuilder();
        $url = $builder->build(
            [
                'method' => Constants::GATEWAY_SLUG,
                'trx_hash' => 'trx-sub-dir',
                'fct_redirect' => 'yes',
                'Ds_Signature' => 'drop-me',
            ],
            '/shop/receipt/?method=redsys&trx_hash=trx-sub-dir&fct_redirect=yes',
            'trx-sub-dir'
        );

        self::assertSame('https://shop.example.com/shop/receipt/?method=redsys&trx_hash=trx-sub-dir', $url);
    }

    public function testDuplicateBrowserReturnBeforeIpnPreservesDeferredSubscriptionAndActivatesTrialDays(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $order = $this->makeOrder(['id' => 313, 'uuid' => 'ord-313', 'total_amount' => 0]);
        $tx = $this->makeTransaction($order, [
            'id' => 615,
            'uuid' => 'trx-sub-trial-313',
            'subscription_id' => 73,
            'total' => 0,
        ]);
        $subscription = new Subscription([
            'id' => 73,
            'uuid' => 'sub-73',
            'parent_order_id' => 313,
            'status' => 'intended',
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'recurring_total' => 2900,
            'currency' => 'EUR',
            'trial_days' => 14,
            'trial_ends_at' => null,
            'next_billing_date' => null,
            'config' => ['is_trial_days_simulated' => 'no'],
            'order' => $order,
            'latest_transaction' => $tx,
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        Subscription::seedRecords([$subscription]);

        $gateway = new RedsysGateway($settings);
        $gateway->makePaymentFromPaymentInstance(new PaymentInstance($order, $tx, $subscription));
        $orderRef = (string) $tx->meta[Constants::META_ORDER_REFERENCE];

        $signedOk = $this->signNotificationPayload([
            'Ds_Order' => $orderRef,
            'Ds_Amount' => '0',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '654321',
            'Ds_MerchantData' => 'trx-sub-trial-313',
        ], $settings);

        // First URLOK arrives before IPN.
        self::assertTrue($gateway->reconcileBrowserReturn($signedOk, 'trx-sub-trial-313'));
        self::assertSame('intended', $subscription->status);
        self::assertSame('yes', $tx->meta['redsys_deferred_stored_credential'] ?? null);

        // Customer refreshes URLOK before IPN arrives: must NOT downgrade subscription to manual.
        self::assertTrue($gateway->reconcileBrowserReturn($signedOk, 'trx-sub-trial-313'));
        self::assertSame('intended', $subscription->status);
        self::assertNotSame('manual', $subscription->collection_method ?? '');
        self::assertSame('yes', $tx->meta['redsys_deferred_stored_credential'] ?? null);

        // Server-to-server IPN delivers COF credential and activates subscription as trialing.
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => $orderRef,
            'Ds_Amount' => '0',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '654321',
            'Ds_MerchantData' => 'trx-sub-trial-313',
            'Ds_Merchant_Identifier' => 'cof-token-73',
            'Ds_Merchant_Cof_Txnid' => 'cof-txnid-73',
            'Ds_ExpiryDate' => '1229',
        ], $settings);

        $ipnResponse = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $ipnResponse->statusCode);
        self::assertSame('OK', $ipnResponse->payload['status']);
        self::assertSame('trialing', $subscription->status);
        self::assertNotEmpty($subscription->trial_ends_at ?? '');
        self::assertSame($subscription->trial_ends_at, $subscription->next_billing_date);
        self::assertArrayHasKey(Constants::META_STORED_CREDENTIAL, $tx->meta);
        self::assertArrayNotHasKey('redsys_deferred_stored_credential', $tx->meta);

        // A later URLOK refresh after IPN must NOT re-add deferred flag.
        self::assertTrue($gateway->reconcileBrowserReturn($signedOk, 'trx-sub-trial-313'));
        self::assertArrayNotHasKey('redsys_deferred_stored_credential', $tx->meta);
    }

    public function testHandleIpnSupportsCancellationType9RejectsPreAuthAndProtectsRefundedState(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder([
            'id' => 314,
            'status' => 'processing',
            'payment_status' => 'partially_refunded',
            'config' => [
                Constants::CONFIG_ORDER_REFERENCE => '2417CANC0001',
                Constants::CONFIG_GATEWAY_CONTEXT => [
                    'order_reference' => '2417CANC0001',
                    'response_code' => '0000',
                ],
                Constants::CONFIG_NOTIFICATION_SNAPSHOT => [
                    'Ds_Order' => '2417CANC0001',
                    'Ds_Response' => '0000',
                ],
            ],
        ]);
        $settledTx = $this->makeTransaction($order, [
            'id' => 616,
            'uuid' => 'trx-canc-314',
            'status' => 'succeeded',
            'total' => 2500,
            'vendor_charge_id' => '2417CANC0001',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417CANC0001',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                Constants::META_RESPONSE_CODE => '0000',
                Constants::META_AUTH_CODE => '112233',
            ],
        ]);
        $refundedTx = $this->makeTransaction($order, [
            'id' => 617,
            'uuid' => 'trx-refunded-314',
            'status' => 'refunded',
            'total' => 1450,
            'vendor_charge_id' => '2417RFND0002',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417RFND0002',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                Constants::META_RESPONSE_CODE => '0000',
                Constants::META_AUTH_CODE => '445566',
            ],
        ]);
        $pendingAbandonedTx = $this->makeTransaction($order, [
            'id' => 618,
            'uuid' => 'trx-abandoned-314',
            'status' => 'pending',
            'total' => 2500,
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417OLD00003',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($settledTx, $refundedTx, $pendingAbandonedTx);
        $gateway = new RedsysGateway($settings);
        $_SERVER['REQUEST_METHOD'] = 'POST';

        // Authorised cancellation IPN (Ds_TransactionType=9, Ds_Response=0400) without Ds_MerchantData.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417CANC0001',
            'Ds_Amount' => '2500',
            'Ds_Currency' => '978',
            'Ds_Response' => '0400',
            'Ds_TransactionType' => '9',
        ], $settings);
        $cancOk = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $cancOk->statusCode);
        self::assertSame('OK', $cancOk->payload['status']);
        self::assertSame('succeeded', $settledTx->status);

        // Declined cancellation IPN (Ds_TransactionType=9, Ds_Response=0950).
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417CANC0001',
            'Ds_Amount' => '2500',
            'Ds_Currency' => '978',
            'Ds_Response' => '0950',
            'Ds_TransactionType' => '9',
        ], $settings);
        $cancKo = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $cancKo->statusCode);
        self::assertSame('KO', $cancKo->payload['status']);

        // Unsupported pre-auth type "1" is rejected with 400.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417CANC0001',
            'Ds_Amount' => '2500',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_TransactionType' => '1',
            'Ds_MerchantData' => 'trx-canc-314',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);

        // Cancellation type "9" against a pending transaction is rejected with 400.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417OLD00003',
            'Ds_Amount' => '2500',
            'Ds_Currency' => '978',
            'Ds_Response' => '0400',
            'Ds_TransactionType' => '9',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);

        // Declined payment IPN against an already-refunded transaction must NOT overwrite status to failed.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417RFND0002',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '9915',
            'Ds_MerchantData' => 'trx-refunded-314',
        ], $settings);
        self::assertSame(400, $this->captureJsonResponse(static fn () => $gateway->handleIPN())->statusCode);
        self::assertSame('refunded', $refundedTx->status);

        // Late declined IPN on a partially_refunded order must NOT overwrite paid order audit context.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417OLD00003',
            'Ds_Amount' => '2500',
            'Ds_Currency' => '978',
            'Ds_Response' => '9915',
            'Ds_MerchantData' => 'trx-abandoned-314',
        ], $settings);
        $lateDecline = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $lateDecline->statusCode);
        self::assertSame('failed', $pendingAbandonedTx->status);
        self::assertSame('2417CANC0001', $order->config[Constants::CONFIG_GATEWAY_CONTEXT]['order_reference']);
        self::assertSame('0000', $order->config[Constants::CONFIG_NOTIFICATION_SNAPSHOT]['Ds_Response']);
    }

    public function testHandleIpnSkipsEmptyModeKeyPopulatesCardFieldsAndPreservesMetaOnSparseReplay(): void
    {
        $settings = $this->makeSettings([
            'payment_mode' => 'live',
            'live_signature_key' => '',
        ]);
        $order = $this->makeOrder(['id' => 315]);
        $tx = $this->makeTransaction($order, [
            'id' => 619,
            'uuid' => 'trx-mode-315',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417MODE0001',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);
        $gateway = new RedsysGateway($settings);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417MODE0001',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '778899',
            'Ds_ProcessedPayMethod' => '1',
            'Ds_Card_Brand' => '1',
            'Ds_Card_Number' => '454881******0004',
            'Ds_MerchantData' => 'trx-mode-315',
        ], $settings, 'test');

        $response = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $response->statusCode);
        self::assertSame('OK', $response->payload['status']);
        self::assertSame('0004', $GLOBALS['_fchub_redsys_gateway_updates'][0]['transaction_data']['card_last_4'] ?? null);
        self::assertSame('1', $GLOBALS['_fchub_redsys_gateway_updates'][0]['transaction_data']['card_brand'] ?? null);

        // Sparser URLOK replay omitting card metadata must not wipe previously captured context.
        $sparseOk = $this->signNotificationPayload([
            'Ds_Order' => '2417MODE0001',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => '778899',
            'Ds_ProcessedPayMethod' => '1',
            'Ds_MerchantData' => 'trx-mode-315',
        ], $settings, 'test');

        self::assertTrue($gateway->reconcileBrowserReturn($sparseOk, 'trx-mode-315'));
        self::assertSame('0004', $tx->meta[Constants::META_GATEWAY_CONTEXT]['card_last4'] ?? null);
        self::assertSame('1', $tx->meta[Constants::META_GATEWAY_CONTEXT]['card_brand'] ?? null);
    }

    public function testPreviouslyIssuedHandoffOrderReferenceSucceedsWhenCustomerPaysInOriginalTab(): void
    {
        $settings = $this->makeSettings();
        $order = $this->makeOrder(['id' => 316, 'total_amount' => 1450]);
        $tx = $this->makeTransaction($order, [
            'id' => 620,
            'uuid' => 'trx-multitab-316',
            'total' => 1450,
            'status' => 'pending',
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($tx);

        $checkoutService = new \FChubRedsys\Gateway\RedsysCheckoutService($settings);
        $checkoutService->prepare($order, $tx);
        $firstHandoff = $checkoutService->buildHandoffPayload($order, $tx, null, true);
        $firstRef = $firstHandoff['order_reference'];

        // Second handoff reload rotates Ds_Order to prevent SIS0051.
        $secondHandoff = $checkoutService->buildHandoffPayload($order, $tx, null, true);
        $secondRef = $secondHandoff['order_reference'];
        self::assertNotSame($firstRef, $secondRef);
        self::assertContains($firstRef, $tx->meta[Constants::META_ISSUED_ORDER_REFERENCES] ?? []);
        self::assertContains($secondRef, $tx->meta[Constants::META_ISSUED_ORDER_REFERENCES] ?? []);

        $gateway = new RedsysGateway($settings);
        $_SERVER['REQUEST_METHOD'] = 'POST';

        // Unissued forged Ds_Order is still rejected.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => '2417FORGED99',
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_MerchantData' => 'trx-multitab-316',
        ], $settings);
        $forgedResponse = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(400, $forgedResponse->statusCode);

        // Customer finishes paying the original tab's Ds_Order -> IPN succeeds and settles that reference.
        $_POST = $this->signNotificationPayload([
            'Ds_Order' => $firstRef,
            'Ds_Amount' => '1450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'TAB1OK',
            'Ds_MerchantData' => 'trx-multitab-316',
        ], $settings);
        $validResponse = $this->captureJsonResponse(static fn () => $gateway->handleIPN());
        self::assertSame(200, $validResponse->statusCode);
        self::assertSame('OK', $validResponse->payload['status']);
        self::assertSame('succeeded', $tx->status);
        self::assertSame($firstRef, $tx->vendor_charge_id);
        self::assertSame($firstRef, $tx->meta[Constants::META_ORDER_REFERENCE]);
        // Order config must also sync back to the actually authorised tab's Ds_Order so future refunds succeed.
        self::assertSame($firstRef, $order->config[Constants::CONFIG_ORDER_REFERENCE]);
    }
}
