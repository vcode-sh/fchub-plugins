<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Support;

use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Redirect\RedsysRedirectSigner;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\RedsysAdvisoryLock;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\OrderTransaction;
use PHPUnit\Framework\TestCase;

abstract class RedsysTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->resetTestEnvironment();
    }

    protected function tearDown(): void
    {
        $this->resetTestEnvironment();
        parent::tearDown();
    }

    protected function makeSettings(array $overrides = []): RedsysSettings
    {
        $settings = new RedsysSettings();
        $settings->settings = array_merge(RedsysSettings::getDefaults(), [
            'is_active' => 'yes',
            'test_merchant_code' => '999008881',
            'test_terminal' => '1',
            'test_signature_key' => 'sq7HjrUOBfKmC576ILgskD5srU870gJ7',
            'live_merchant_code' => '888008881',
            'live_terminal' => '2',
            'live_signature_key' => 'sq7HjrUOBfKmC576ILgskD5srU870gJ7',
        ], $overrides);

        return $settings;
    }

    protected function makeOrder(array $attributes = []): Order
    {
        return new Order(array_merge([
            'id' => 101,
            'invoice_no' => 'INV-101',
            'payment_method' => Constants::GATEWAY_SLUG,
            'config' => [],
        ], $attributes));
    }

    protected function makeTransaction(Order $order, array $attributes = []): OrderTransaction
    {
        return new OrderTransaction(array_merge([
            'id' => 501,
            'uuid' => 'trx-501',
            'order_id' => $order->id,
            'order' => $order,
            'payment_method' => $order->payment_method ?? Constants::GATEWAY_SLUG,
            'currency' => 'EUR',
            'total' => 1450,
            'status' => 'pending',
            'meta' => [],
            'vendor_charge_id' => '',
        ], $attributes));
    }

    protected function seedOrders(Order ...$orders): void
    {
        Order::seedRecords($orders);
    }

    protected function seedTransactions(OrderTransaction ...$transactions): void
    {
        OrderTransaction::seedRecords($transactions);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    protected function signNotificationPayload(array $payload, ?RedsysSettings $settings = null): array
    {
        $settings ??= $this->makeSettings();
        $payload = array_merge([
            'Ds_MerchantCode' => $settings->getMerchantCode(),
            'Ds_Terminal' => $settings->getTerminal(),
            'Ds_TransactionType' => '0',
        ], $payload);
        $orderReference = (string) (
            $payload['Ds_Order']
            ?? $payload['DS_ORDER']
            ?? $payload['DS_MERCHANT_ORDER']
            ?? ''
        );

        $merchantParameters = RedsysMerchantParameters::encode($payload);
        $signature = (new RedsysRedirectSigner())->createSignature(
            $settings->getSignatureKey(),
            $merchantParameters,
            $orderReference
        );

        return [
            'Ds_SignatureVersion' => Constants::SIGNATURE_VERSION,
            'Ds_MerchantParameters' => $merchantParameters,
            'Ds_Signature' => $signature,
        ];
    }

    protected function captureJsonResponse(callable $callback): WpJsonResponseException
    {
        try {
            $callback();
        } catch (WpJsonResponseException $exception) {
            return $exception;
        }

        self::fail('Expected wp_send_json() to be intercepted.');
    }

    protected function captureRedirect(callable $callback): WpRedirectException
    {
        try {
            $callback();
        } catch (WpRedirectException $exception) {
            return $exception;
        }

        self::fail('Expected wp_safe_redirect() to be intercepted.');
    }

    protected function captureDie(callable $callback): WpDieException
    {
        try {
            $callback();
        } catch (WpDieException $exception) {
            return $exception;
        }

        self::fail('Expected wp_die() to be intercepted.');
    }

    private function resetTestEnvironment(): void
    {
        $_GET = [];
        $_POST = [];
        $_SERVER = [];

        Order::resetRecords();
        OrderTransaction::resetRecords();
        RedsysAdvisoryLock::resetHeldLocks();
        unset($GLOBALS['wpdb']);

        if (class_exists(\FluentCart\App\Models\Cart::class)) {
            \FluentCart\App\Models\Cart::resetRecords();
        }

        if (class_exists(\FluentCart\App\Models\Subscription::class)) {
            \FluentCart\App\Models\Subscription::resetRecords();
        }

        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- PHPUnit fixtures seed shared WordPress stub state for each scenario.
        $GLOBALS['_fchub_redsys_test_order_mode'] = 'test';
        $GLOBALS['_fchub_redsys_test_currency'] = 'EUR';
        $GLOBALS['_fchub_redsys_test_charge_sub_as_onetime'] = false;
        $GLOBALS['_fchub_redsys_throw_json'] = true;
        $GLOBALS['_fchub_redsys_throw_redirects'] = true;
        $GLOBALS['_fchub_redsys_test_site_url'] = 'https://shop.example.com';
        $GLOBALS['_fchub_redsys_test_listener_url'] = 'https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys';
        $GLOBALS['_fchub_redsys_test_success_url_base'] = 'https://shop.example.com/receipt/';
        $GLOBALS['_fchub_redsys_test_cancel_url'] = 'https://shop.example.com/checkout/';
        $GLOBALS['_fchub_redsys_test_customer_order_url_base'] = 'https://shop.example.com/account/order/';
        $GLOBALS['_fchub_redsys_test_wp_salt'] = 'fchub-redsys-test-salt';
        $GLOBALS['_fchub_redsys_test_current_user_can'] = true;
        $GLOBALS['_fchub_redsys_test_is_admin'] = true;
        $GLOBALS['_fchub_redsys_test_actions'] = [];
        $GLOBALS['_fchub_redsys_test_filters'] = [];
        $GLOBALS['_fchub_redsys_test_options'] = [];
        $GLOBALS['_fchub_redsys_test_scheduled_actions'] = [];
        $GLOBALS['_fchub_redsys_test_action_scheduler_next_id'] = 1;
        $GLOBALS['_fchub_redsys_test_wp_remote_get_response'] = null;
        $GLOBALS['_fchub_redsys_test_logs'] = [];
        $GLOBALS['_fchub_redsys_test_subscription_logs'] = [];
        $GLOBALS['_fchub_redsys_test_recorded_renewals'] = [];
        $GLOBALS['_fchub_redsys_test_synced_subscriptions'] = [];
        $GLOBALS['_fchub_redsys_test_subscription_activated_events'] = [];
        $GLOBALS['_fchub_redsys_gateway_updates'] = [];
        // phpcs:enable

        unset(
            $GLOBALS['_fchub_redsys_last_json_response'],
            $GLOBALS['_fchub_redsys_last_redirect'],
            $GLOBALS['_fchub_redsys_last_status_header'],
            $GLOBALS['_fchub_redsys_last_wp_die'],
            $GLOBALS['_fchub_redsys_last_wp_remote_get']
        );
    }
}
