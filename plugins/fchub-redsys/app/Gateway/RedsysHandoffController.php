<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Services\Payments\PaymentHelper;

defined('ABSPATH') || exit;

final class RedsysHandoffController
{
    private readonly RedsysHandoffTransactionResolver $transactionResolver;

    private readonly RedsysHandoffPageRenderer $pageRenderer;

    private readonly RedsysHandoffFailureResponder $failureResponder;

    private readonly RedsysTransactionOrderResolver $orderResolver;

    public function __construct(
        ?RedsysTransactionLocator $locator = null,
        ?RedsysCheckoutContextPersister $contextPersister = null,
        ?RedsysHandoffTransactionResolver $transactionResolver = null,
        ?RedsysHandoffPageRenderer $pageRenderer = null,
        ?RedsysHandoffFailureResponder $failureResponder = null,
        ?RedsysTransactionOrderResolver $orderResolver = null
    ) {
        unset($contextPersister);
        $locator ??= new RedsysTransactionLocator();
        $this->orderResolver = $orderResolver ?? new RedsysTransactionOrderResolver();
        $this->transactionResolver = $transactionResolver ?? new RedsysHandoffTransactionResolver($locator, $this->orderResolver);
        $this->pageRenderer = $pageRenderer ?? new RedsysHandoffPageRenderer();
        $this->failureResponder = $failureResponder ?? new RedsysHandoffFailureResponder();
    }

    /**
     * @return void
     */
    public function maybeRender(): void
    {
        if (!$this->isHandoffRequest()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys handoff requests come from the signed checkout flow, not a nonce-backed WordPress form.
        $transactionHash = $this->queryString('trx_hash');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys handoff requests come from the signed checkout flow, not a nonce-backed WordPress form.
        $handoffToken = $this->queryString('handoff_token');

        if ($transactionHash === '') {
            $this->failureResponder->missingTransactionHash();
        }

        if ($handoffToken === '') {
            $this->failureResponder->invalidAccessToken();
        }

        $transaction = $this->transactionResolver->resolve($transactionHash, $handoffToken);
        $order = is_object($transaction) ? $this->orderResolver->resolveForTransaction($transaction) : null;

        if (!is_object($transaction) || !is_object($order)) {
            $this->failureResponder->invalidAccessToken();
        }

        if ($this->isPaymentFinalized($order, $transaction)) {
            $this->sendNoCacheHeaders();
            $this->redirectToReceipt(ObjectAccess::getString($transaction, 'uuid'));
        }

        if ($this->isOrderCanceled($order)) {
            $this->failureResponder->invalidAccessToken();
        }

        $settings = new RedsysSettings();

        try {
            $payload = (new RedsysCheckoutService($settings))->buildHandoffPayload($order, $transaction);
            $this->assertRenderablePayload($payload);
        } catch (\Throwable $throwable) {
            $this->failureResponder->handoffRenderFailure($transaction, $throwable, $settings);
        }

        $this->sendNoCacheHeaders();

        // Keep the short-lived handoff token valid until TTL or transaction settlement
        // so browser back/refresh does not trap customers on a dead 403 error screen.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer returns the complete escaped handoff document for the browser POST relay.
        echo $this->pageRenderer->render(
            $payload['action_url'],
            $payload['fields'],
            RedsysGateway::getCancelUrl()
        );
        exit;
    }

    public static function buildHandoffUrl(string $transactionHash, string $handoffToken): string
    {
        $baseUrl = function_exists('home_url') ? home_url('/') : site_url('/');

        return add_query_arg([
            Constants::QUERY_ACTION => Constants::ACTION_HANDOFF,
            'trx_hash' => $transactionHash,
            'handoff_token' => $handoffToken,
        ], $baseUrl);
    }

    /**
     * @param array<string, string> $fields
     */
    public function renderHtml(string $actionUrl, array $fields, string $returnUrl = ''): string
    {
        return $this->pageRenderer->render($actionUrl, $fields, $returnUrl);
    }

    private function isPaymentFinalized(object $order, object $transaction): bool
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

    private function isOrderCanceled(object $order): bool
    {
        $orderStatus = strtolower(trim(ObjectAccess::getString($order, 'status')));

        return in_array($orderStatus, ['canceled', 'cancelled'], true);
    }

    /**
     * @param array{
     *     action_url: string,
     *     fields: array<string, string>
     * } $payload
     */
    private function assertRenderablePayload(array $payload): void
    {
        $actionUrl = trim($payload['action_url']);
        if (!in_array($actionUrl, [Constants::REDIRECT_TEST_URL, Constants::REDIRECT_LIVE_URL], true)) {
            throw new \RuntimeException('Invalid Redsys redirect action URL.');
        }

        foreach (['Ds_SignatureVersion', 'Ds_MerchantParameters', 'Ds_Signature'] as $requiredField) {
            if (trim((string) ($payload['fields'][$requiredField] ?? '')) === '') {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal validation exception, not HTML output.
                throw new \RuntimeException('Missing Redsys handoff field: ' . $requiredField);
            }
        }
    }

    private function sendNoCacheHeaders(): void
    {
        if (headers_sent()) {
            return;
        }

        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    }

    private function isHandoffRequest(): bool
    {
        return $this->queryString(Constants::QUERY_ACTION) === Constants::ACTION_HANDOFF;
    }

    /**
     * @return never
     */
    private function redirectToReceipt(string $transactionHash): void
    {
        if ($transactionHash === '') {
            $this->failureResponder->completedTransactionWithoutHash();
        }

        wp_safe_redirect((new PaymentHelper(Constants::GATEWAY_SLUG))->successUrl($transactionHash));
        exit;
    }

    private function queryString(string $key): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys handoff requests come from the signed checkout flow, not a nonce-backed WordPress form.
        if (!isset($_GET[$key]) || !is_scalar($_GET[$key])) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public Redsys handoff requests come from the signed checkout flow, not a nonce-backed WordPress form.
        return sanitize_text_field((string) wp_unslash((string) $_GET[$key]));
    }
}
