<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

// phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
final class RedsysHandoffFailureResponder
{
    public function __construct(
        private readonly RedsysGatewayLogger $logger = new RedsysGatewayLogger(),
        private readonly RedsysDiagnosticsEventStore $diagnosticsEventStore = new RedsysDiagnosticsEventStore()
    ) {
    }

    /**
     * @return never
     */
    public function missingTransactionHash(): void
    {
        $this->diagnosticsEventStore->storeLastError(
            __('Redsys handoff rejected', Constants::TEXT_DOMAIN),
            'Missing transaction hash for Redsys handoff.',
            [
                'status' => 'error',
                'code' => 'handoff_missing_transaction_hash',
                'source' => 'handoff',
            ]
        );
        $this->fail(400, __('Missing transaction hash for Redsys handoff.', Constants::TEXT_DOMAIN));
    }

    /**
     * @return never
     */
    public function transactionNotFound(): void
    {
        $this->diagnosticsEventStore->storeLastError(
            __('Redsys handoff rejected', Constants::TEXT_DOMAIN),
            'Unable to locate the FluentCart transaction for Redsys handoff.',
            [
                'status' => 'error',
                'code' => 'handoff_transaction_not_found',
                'source' => 'handoff',
            ]
        );
        $this->fail(404, __('Unable to locate the FluentCart transaction for Redsys handoff.', Constants::TEXT_DOMAIN));
    }

    /**
     * @return never
     */
    public function invalidAccessToken(): void
    {
        $this->diagnosticsEventStore->storeLastError(
            __('Redsys handoff rejected', Constants::TEXT_DOMAIN),
            'Invalid or expired Redsys handoff token.',
            [
                'status' => 'error',
                'code' => 'handoff_invalid_token',
                'source' => 'handoff',
            ]
        );
        $this->fail(
            403,
            __('This Redsys checkout handoff link is no longer valid. Please return to checkout and try again.', Constants::TEXT_DOMAIN)
        );
    }

    /**
     * @return never
     */
    public function completedTransactionWithoutHash(): void
    {
        $this->diagnosticsEventStore->storeLastError(
            __('Redsys handoff rejected', Constants::TEXT_DOMAIN),
            'This Redsys payment is already complete.',
            [
                'status' => 'warning',
                'code' => 'handoff_transaction_complete',
                'source' => 'handoff',
            ]
        );
        $this->fail(409, __('This Redsys payment is already complete.', Constants::TEXT_DOMAIN));
    }

    /**
     * @return never
     */
    public function handoffRenderFailure(
        object $transaction,
        \Throwable $throwable,
        RedsysSettings $settings
    ): void {
        $this->diagnosticsEventStore->storeLastError(
            __('Redsys handoff render failed', Constants::TEXT_DOMAIN),
            $throwable->getMessage(),
            [
                'status' => 'error',
                'code' => 'handoff_render_failed',
                'source' => 'handoff',
            ],
            $transaction
        );
        $this->logHandoffFailure($transaction, $throwable);

        $this->fail(
            500,
            $settings->getMode() === 'test'
                ? $throwable->getMessage()
                : __('We could not hand the checkout over to Redsys. Please return to the checkout and try again.', Constants::TEXT_DOMAIN)
        );
    }

    /**
     * @return never
     */
    private function fail(int $statusCode, string $message): void
    {
        status_header($statusCode);

        $checkoutUrl = RedsysGateway::getCancelUrl();
        $args = [
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Numeric response code is passed to wp_die as control data, not rendered HTML.
            'response' => $statusCode,
        ];

        if ($checkoutUrl !== '') {
            $args['link_url'] = $checkoutUrl;
            $args['link_text'] = __('Return to checkout', Constants::TEXT_DOMAIN);
        }

        wp_die(esc_html($message), esc_html__('Redsys checkout', Constants::TEXT_DOMAIN), $args);
        exit;
    }

    private function logHandoffFailure(object $transaction, \Throwable $throwable): void
    {
        $this->logger->log(
            __('Redsys handoff render failed', Constants::TEXT_DOMAIN),
            $throwable->getMessage(),
            $transaction,
            'error',
            [
                'source' => 'handoff',
            ]
        );
    }
}
