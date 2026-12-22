<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysMitRenewalPayloadBuilder;
use FChubRedsys\Subscription\RedsysStoredCredential;

final class RedsysMitRenewalRequestBuilder
{
    public function __construct(
        private readonly ?RedsysMitRenewalPayloadBuilder $payloadBuilder = null,
        private readonly ?RedsysRestSigner $signer = null
    ) {
    }

    public function build(RedsysMitRenewalContext $context, RedsysStoredCredential $credential): RedsysRestRequest
    {
        $configuration = $context->restConfiguration();
        $payload = ($this->payloadBuilder ?? new RedsysMitRenewalPayloadBuilder())->build($context, $credential);
        $encodedParameters = RedsysMerchantParameters::encode($payload->merchantParameters());
        $signature = ($this->signer ?? new RedsysRestSigner())->sign(
            $configuration->signatureKey(),
            $encodedParameters,
            $context->orderReference
        );

        return new RedsysRestRequest(
            $configuration->endpoint(),
            $context->orderReference,
            $encodedParameters,
            $signature,
            $configuration->signatureVersion()
        );
    }
}
