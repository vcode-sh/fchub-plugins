<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Cart;
use FluentCart\App\Services\Payments\PaymentHelper;

defined('ABSPATH') || exit;

final class RedsysBrowserReturnController
{
    public const ACTION_RETURN_OK = 'return_ok';

    private readonly RedsysTransactionOrderResolver $orderResolver;

    private readonly RedsysCustomerOrderUrlBuilder $orderUrlBuilder;

    public function __construct(
        private readonly RedsysTransactionLocator $locator = new RedsysTransactionLocator(),
        private ?RedsysGateway $gateway = null,
        ?RedsysTransactionOrderResolver $orderResolver = null,
        ?RedsysCustomerOrderUrlBuilder $orderUrlBuilder = null
    ) {
        $this->orderResolver = $orderResolver ?? new RedsysTransactionOrderResolver();
        $this->orderUrlBuilder = $orderUrlBuilder ?? new RedsysCustomerOrderUrlBuilder();
    }

    public function maybeRedirect(): void
    {
        $action = $this->returnAction();
        if ($action === '') {
            return;
        }

        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
        }

        $query = $this->currentQuery();
        $redirectUrl = $action === self::ACTION_RETURN_OK
            ? $this->resolveOkRedirectUrl($query)
            : $this->resolveRedirectUrl($query);

        wp_safe_redirect($redirectUrl);
        exit;
    }

    /**
     * @param array<string, mixed> $query
     */
    public function resolveOkRedirectUrl(array $query): string
    {
        $transactionHash = sanitize_text_field((string) ($query['trx_hash'] ?? ''));

        if ($transactionHash === '') {
            return RedsysGateway::getCancelUrl();
        }

        if ($this->hasSignedReturnParameters($query)) {
            $this->gateway()->reconcileBrowserReturn($query, $transactionHash);
        }

        return (new PaymentHelper(Constants::GATEWAY_SLUG))->successUrl($transactionHash);
    }

    /**
     * @param array<string, mixed> $query
     */
    public function resolveRedirectUrl(array $query): string
    {
        $transactionHash = sanitize_text_field((string) ($query['trx_hash'] ?? ''));

        if ($transactionHash === '') {
            return RedsysGateway::getCancelUrl();
        }

        if ($this->hasSignedReturnParameters($query)) {
            $this->gateway()->reconcileBrowserReturn($query, $transactionHash);
        }

        $transaction = $this->locator->findByCurrentTransactionUuid($transactionHash);

        if (!is_object($transaction)) {
            return RedsysGateway::getCancelUrl();
        }

        $order = $this->orderResolver->resolveForTransaction($transaction);

        if (!is_object($order)) {
            return RedsysGateway::getCancelUrl();
        }

        $currentTransaction = $this->locator->findCurrentTransactionForOrder($order);
        $currentHash = is_object($currentTransaction)
            ? sanitize_text_field(ObjectAccess::getString($currentTransaction, 'uuid'))
            : '';

        if ($currentHash === '' || !hash_equals($currentHash, $transactionHash)) {
            return RedsysGateway::getCancelUrl();
        }

        if ($this->isOrderFinalized($order, $transaction)) {
            return (new PaymentHelper(Constants::GATEWAY_SLUG))->successUrl($transactionHash);
        }

        $failureMessage = $this->resolveFailureMessage($transaction);
        $this->storePendingReturnNotice($transaction, $failureMessage);

        $cartRedirectUrl = $this->attachNoticeAndResolveCheckoutUrl($order, $failureMessage);
        if ($cartRedirectUrl !== null) {
            return $cartRedirectUrl;
        }

        $retryCheckoutUrl = $this->buildCustomCheckoutRetryUrl($order);
        if ($retryCheckoutUrl !== null) {
            return $retryCheckoutUrl;
        }

        $orderUrl = $this->orderUrlBuilder->build($order);
        if ($orderUrl !== null) {
            return add_query_arg([
                'redsys_status' => 'failed',
                'redsys_message' => $failureMessage,
            ], $orderUrl);
        }

        return add_query_arg([
            'redsys_status' => 'failed',
            'redsys_message' => $failureMessage,
        ], RedsysGateway::getCancelUrl());
    }

    private function resolveFailureMessage(object $transaction): string
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $storedReason = trim((string) ($meta[Constants::META_FAILURE_REASON] ?? ''));
        if ($storedReason !== '') {
            return $storedReason;
        }

        $responseCode = trim((string) ($meta[Constants::META_RESPONSE_CODE] ?? ''));
        if ($responseCode !== '' && !RedsysResponseCodes::isPaymentAuthorised($responseCode)) {
            return RedsysResponseCodes::describe($responseCode);
        }

        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
        return __('Your Redsys payment was cancelled or declined. You can try again or choose another payment method.', Constants::TEXT_DOMAIN);
    }

    private function attachNoticeAndResolveCheckoutUrl(object $order, string $failureMessage): ?string
    {
        $cart = $this->findUsableCartForOrder($order);
        if (!is_object($cart)) {
            return null;
        }

        $checkoutData = ObjectAccess::getArray($cart, 'checkout_data');
        $checkoutData = $this->clearPinnedPaymentMethod($checkoutData);
        $checkoutData['__checkout_error_notices'] = [$failureMessage];
        $checkoutData[Constants::META_PENDING_RETURN_NOTICE] = $failureMessage;
        ObjectAccess::setArray($cart, 'checkout_data', $checkoutData);

        if (method_exists($cart, 'save')) {
            $cart->save();
        }

        do_action('fluent_cart/cart/cart_data_items_updated', [
            'cart' => $cart,
            'scope' => 'payment_failed_return',
            'scope_data' => Constants::GATEWAY_SLUG,
        ]);

        $checkoutUrl = RedsysGateway::getCancelUrl();
        $cartHash = trim(ObjectAccess::getString($cart, 'cart_hash'));

        if ($cartHash !== '' && $this->isHashResolvableCart($cart, $checkoutData)) {
            return add_query_arg(['fct_cart_hash' => $cartHash], $checkoutUrl);
        }

        return $checkoutUrl;
    }

    private function findUsableCartForOrder(object $order): ?object
    {
        $orderId = ObjectAccess::getInt($order, 'id');
        if ($orderId <= 0 || !class_exists(Cart::class)) {
            return null;
        }

        $carts = Cart::query()
            ->where('order_id', $orderId)
            ->orderBy('updated_at', 'desc')
            ->get();

        foreach ($carts as $cart) {
            if (strtolower(trim(ObjectAccess::getString($cart, 'stage'))) === 'completed') {
                continue;
            }

            $cartData = ObjectAccess::get($cart, 'cart_data');
            if (is_array($cartData) && $cartData === []) {
                continue;
            }

            return $cart;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $checkoutData
     * @return array<string, mixed>
     */
    private function clearPinnedPaymentMethod(array $checkoutData): array
    {
        unset($checkoutData['payment_method']);

        if (is_array($checkoutData['form_data'] ?? null)) {
            unset($checkoutData['form_data']['_fct_pay_method']);
        }

        return $checkoutData;
    }

    /**
     * @param array<string, mixed> $checkoutData
     */
    private function isHashResolvableCart(object $cart, array $checkoutData): bool
    {
        if (($checkoutData['custom_checkout'] ?? '') === 'yes') {
            return true;
        }

        $cartGroup = trim(ObjectAccess::getString($cart, 'cart_group'));
        if ($cartGroup === '') {
            return false;
        }

        $groups = apply_filters('fluent_cart/cart/hash_resolvable_cart_groups', ['instant']);
        $allowedGroups = is_array($groups)
            ? array_values(array_filter(array_map('strval', $groups)))
            : ['instant'];

        if ($allowedGroups === []) {
            $allowedGroups = ['instant'];
        }

        return in_array($cartGroup, $allowedGroups, true);
    }

    private function storePendingReturnNotice(object $transaction, string $failureMessage): void
    {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $meta[Constants::META_PENDING_RETURN_NOTICE] = $failureMessage;
        ObjectAccess::setArray($transaction, 'meta', $meta);

        if (method_exists($transaction, 'save')) {
            $transaction->save();
        }
    }

    private function buildCustomCheckoutRetryUrl(object $order): ?string
    {
        $orderHash = trim(ObjectAccess::getString($order, 'uuid'));
        if ($orderHash === '') {
            return null;
        }

        if (class_exists(PaymentHelper::class)) {
            $link = trim((string) PaymentHelper::getCustomPaymentLink($orderHash));
            if ($link !== '') {
                return $link;
            }
        }

        $baseUrl = function_exists('home_url') ? home_url('/') : site_url('/');

        return add_query_arg([
            'fluent-cart' => 'custom_checkout',
            'order_hash' => $orderHash,
        ], $baseUrl);
    }

    private function isOrderFinalized(object $order, object $transaction): bool
    {
        $transactionStatus = strtolower(trim(ObjectAccess::getString($transaction, 'status')));
        if (in_array($transactionStatus, [Status::TRANSACTION_SUCCEEDED, 'refunded', 'authorized'], true)) {
            return true;
        }

        $paymentStatus = strtolower(trim(ObjectAccess::getString($order, 'payment_status')));
        $orderStatus = strtolower(trim(ObjectAccess::getString($order, 'status')));

        return in_array($paymentStatus, [Status::PAYMENT_PAID, 'refunded', 'partially_refunded', 'authorized'], true)
            || in_array($orderStatus, [Status::ORDER_COMPLETED, 'processing'], true);
    }

    public static function buildOkReturnUrl(string $transactionHash): string
    {
        $baseUrl = function_exists('home_url') ? home_url('/') : site_url('/');

        return add_query_arg([
            Constants::QUERY_ACTION => self::ACTION_RETURN_OK,
            'trx_hash' => $transactionHash,
        ], $baseUrl);
    }

    public static function buildKoReturnUrl(string $transactionHash): string
    {
        $baseUrl = function_exists('home_url') ? home_url('/') : site_url('/');

        return add_query_arg([
            Constants::QUERY_ACTION => Constants::ACTION_RETURN_KO,
            'trx_hash' => $transactionHash,
        ], $baseUrl);
    }

    private function returnAction(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- fast-path guard before inspecting public Redsys browser return parameters.
        if (!isset($_GET[Constants::QUERY_ACTION]) || !is_scalar($_GET[Constants::QUERY_ACTION])) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys browser return action without a WordPress nonce.
        $action = sanitize_text_field((string) wp_unslash((string) $_GET[Constants::QUERY_ACTION]));

        return in_array($action, [Constants::ACTION_RETURN_KO, self::ACTION_RETURN_OK], true)
            ? $action
            : '';
    }

    private function gateway(): RedsysGateway
    {
        return $this->gateway ??= new RedsysGateway();
    }

    /**
     * @param array<string, mixed> $query
     */
    private function hasSignedReturnParameters(array $query): bool
    {
        foreach (['Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature'] as $field) {
            if (!isset($query[$field]) || $query[$field] === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function currentQuery(): array
    {
        $query = [];

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys KO returns carry gateway/browser query parameters without a WordPress nonce.
        foreach ($_GET as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $queryKey = sanitize_text_field((string) wp_unslash((string) $key));

            if ($queryKey === '') {
                continue;
            }

            $rawValue = (string) wp_unslash((string) $value);
            $query[$queryKey] = in_array(
                $queryKey,
                ['Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature'],
                true
            ) ? trim($rawValue) : sanitize_text_field($rawValue);
        }

        return $query;
    }
}
