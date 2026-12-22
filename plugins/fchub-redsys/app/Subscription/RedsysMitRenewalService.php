<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Rest\RedsysMitRenewalRequestBuilder;
use FChubRedsys\Rest\RedsysMitRenewalResponseVerifier;
use FChubRedsys\Rest\RedsysRestClient;
use FChubRedsys\Rest\RedsysRestClientInterface;
use FChubRedsys\Rest\RedsysRestSigner;

final class RedsysMitRenewalService
{
    private readonly RedsysRestClientInterface $client;

    private readonly RedsysRestSigner $signer;

    private readonly RedsysMitRenewalRequestBuilder $requestBuilder;

    public function __construct(
        ?RedsysRestClientInterface $client = null,
        ?RedsysRestSigner $signer = null,
        ?RedsysMitRenewalRequestBuilder $requestBuilder = null
    ) {
        $this->client = $client ?? new RedsysRestClient();
        $this->signer = $signer ?? new RedsysRestSigner();
        $this->requestBuilder = $requestBuilder ?? new RedsysMitRenewalRequestBuilder(
            null,
            $this->signer
        );
    }

    public function renew(RedsysMitRenewalContext $context, RedsysStoredCredential $credential): RedsysMitRenewalResult
    {
        $request = $this->requestBuilder->build($context, $credential);
        $response = $this->client->send($request);

        return (new RedsysMitRenewalResponseVerifier(
            $context->restConfiguration(),
            $this->signer
        ))->verify($context, $credential, $response);
    }
}
