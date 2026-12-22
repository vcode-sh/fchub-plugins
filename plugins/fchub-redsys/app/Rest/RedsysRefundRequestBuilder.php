<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Redirect\RedsysMerchantParameters;

final class RedsysRefundRequestBuilder
{
    public function __construct(
        private readonly RedsysRestConfiguration $configuration,
        private readonly RedsysRestSigner $signer = new RedsysRestSigner()
    ) {
    }

    public function build(RedsysRefundRequest $refundRequest): RedsysRestRequest
    {
        $merchantParameters = [
            'DS_MERCHANT_ORDER' => $refundRequest->orderReference(),
            'DS_MERCHANT_MERCHANTCODE' => $this->configuration->merchantCode(),
            'DS_MERCHANT_TERMINAL' => $this->configuration->terminal(),
            'DS_MERCHANT_TRANSACTIONTYPE' => '3',
            'DS_MERCHANT_CURRENCY' => $refundRequest->currency(),
            'DS_MERCHANT_AMOUNT' => $refundRequest->formattedAmount(),
        ];

        if ($refundRequest->authorisationCode() !== null) {
            $merchantParameters['DS_MERCHANT_AUTHORISATIONCODE'] = $refundRequest->authorisationCode();
        }

        $encodedParameters = RedsysMerchantParameters::encode($merchantParameters);
        $signature = $this->signer->sign(
            $this->configuration->signatureKey(),
            $encodedParameters,
            $refundRequest->orderReference()
        );

        return new RedsysRestRequest(
            $this->configuration->endpoint(),
            $refundRequest->orderReference(),
            $encodedParameters,
            $signature,
            $this->configuration->signatureVersion()
        );
    }
}
