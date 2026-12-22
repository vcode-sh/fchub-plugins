<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

final class RedsysCheckoutContextStateBuilder
{
    private readonly RedsysGatewayContextBuilder $gatewayContextBuilder;

    public function __construct(?RedsysGatewayContextBuilder $gatewayContextBuilder = null)
    {
        $this->gatewayContextBuilder = $gatewayContextBuilder ?? new RedsysGatewayContextBuilder();
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function transactionState(
        string $orderReference,
        string $transactionUuid,
        string $mode,
        string $merchantCode,
        string $terminal,
        ?string $signatureKey = null,
        array $extra = []
    ): array {
        $state = [
            Constants::META_ORDER_REFERENCE => $orderReference,
            Constants::META_TRANSACTION_UUID => $transactionUuid,
            Constants::META_PAYMENT_MODE => $mode,
            Constants::META_MERCHANT_CODE => $merchantCode,
            Constants::META_TERMINAL => $terminal,
            Constants::META_GATEWAY_CONTEXT => $this->gatewayContextBuilder->buildCheckoutContext(
                $orderReference,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey
            ),
        ];

        if ($signatureKey !== null && trim($signatureKey) !== '') {
            $state[Constants::META_SIGNATURE_KEY_FINGERPRINT] = hash('sha256', trim($signatureKey));
        }

        return array_merge($state, $extra);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function orderState(
        string $orderReference,
        string $transactionUuid,
        string $mode,
        string $merchantCode,
        string $terminal,
        ?string $signatureKey = null,
        array $extra = []
    ): array {
        $state = [
            Constants::CONFIG_ORDER_REFERENCE => $orderReference,
            Constants::CONFIG_TRANSACTION_UUID => $transactionUuid,
            Constants::CONFIG_PAYMENT_MODE => $mode,
            Constants::CONFIG_MERCHANT_CODE => $merchantCode,
            Constants::CONFIG_TERMINAL => $terminal,
            Constants::CONFIG_GATEWAY_CONTEXT => $this->gatewayContextBuilder->buildCheckoutContext(
                $orderReference,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey
            ),
        ];

        if ($signatureKey !== null && trim($signatureKey) !== '') {
            $state[Constants::CONFIG_SIGNATURE_KEY_FINGERPRINT] = hash('sha256', trim($signatureKey));
        }

        return array_merge($state, $extra);
    }
}
