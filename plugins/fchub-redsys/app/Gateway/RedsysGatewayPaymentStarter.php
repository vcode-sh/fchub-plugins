<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FluentCart\App\Services\Payments\PaymentInstance;

final class RedsysGatewayPaymentStarter
{
    public function __construct(
        private readonly RedsysSettings $settings,
        private readonly RedsysGatewayLogger $logger = new RedsysGatewayLogger(),
        private readonly RedsysDiagnosticsEventStore $diagnosticsEventStore = new RedsysDiagnosticsEventStore()
    ) {
    }

    /**
     * @return array{status: string, message: string, redirect_to: string}|\WP_Error
     */
    public function start(PaymentInstance $paymentInstance, bool $chargeAsOneTime = false): array|\WP_Error
    {
        try {
            $subscription = $chargeAsOneTime ? null : ($paymentInstance->subscription ?: null);
            $redirectUrl = (new RedsysCheckoutService($this->settings))->prepare(
                $paymentInstance->order,
                $paymentInstance->transaction,
                $subscription
            );

            return [
                'status' => 'success',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Checkout copy intentionally uses the shared plugin text-domain constant.
                'message' => __('Redirecting to Redsys...', Constants::TEXT_DOMAIN),
                'redirect_to' => $redirectUrl,
            ];
        } catch (\Throwable $throwable) {
            $this->diagnosticsEventStore->storeLastError(
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Diagnostic labels intentionally use the shared plugin text-domain constant.
                __('Redsys handoff failed', Constants::TEXT_DOMAIN),
                $throwable->getMessage(),
                [
                    'status' => 'error',
                    'code' => 'checkout_handoff_failed',
                    'source' => 'checkout_start',
                ],
                $paymentInstance->transaction ?? null
            );
            $this->logger->log(
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Diagnostic labels intentionally use the shared plugin text-domain constant.
                __('Redsys handoff failed', Constants::TEXT_DOMAIN),
                $throwable->getMessage(),
                $paymentInstance->transaction ?? null,
                'error',
                [
                    'source' => 'checkout_start',
                ]
            );

            return new \WP_Error(
                $this->resolveErrorCode($throwable),
                $this->resolveCustomerMessage($throwable)
            );
        }
    }

    private function resolveErrorCode(\Throwable $throwable): string
    {
        $message = $throwable->getMessage();

        if (str_contains($message, 'positive payment amount')) {
            return 'redsys_invalid_amount';
        }

        if (str_contains($message, 'currency')) {
            return 'redsys_unsupported_currency';
        }

        if (
            str_contains($message, 'not activated')
            || str_contains($message, 'merchant code')
            || str_contains($message, 'terminal')
            || str_contains($message, 'signature key')
        ) {
            return 'redsys_not_configured';
        }

        return 'redsys_checkout_failed';
    }

    private function resolveCustomerMessage(\Throwable $throwable): string
    {
        $rawMessage = trim($throwable->getMessage());

        if ($this->settings->getMode() === 'test' && $rawMessage !== '') {
            return $rawMessage;
        }

        return match ($this->resolveErrorCode($throwable)) {
            // phpcs:disable WordPress.WP.I18n.NonSingularStringLiteralDomain -- Frontend checkout copy intentionally uses the shared plugin text-domain constant.
            'redsys_invalid_amount' => __(
                'Redsys cannot process a zero-amount payment. Please choose another payment method.',
                Constants::TEXT_DOMAIN
            ),
            'redsys_unsupported_currency' => $rawMessage !== ''
                ? $rawMessage
                : __('This currency is not supported by Redsys. Please choose another payment method.', Constants::TEXT_DOMAIN),
            'redsys_not_configured' => __(
                'Redsys is temporarily unavailable due to incomplete store configuration. '
                . 'Please choose another payment method or contact the store.',
                Constants::TEXT_DOMAIN
            ),
            default => __(
                'We could not start the Redsys payment. Please try again or choose another payment method.',
                Constants::TEXT_DOMAIN
            ),
            // phpcs:enable WordPress.WP.I18n.NonSingularStringLiteralDomain
        };
    }
}
