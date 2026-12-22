<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Gateway\RedsysSettings;

final class RedsysRefundService
{
    public function __construct(
        private readonly RedsysRefundRequestBuilder $requestBuilder,
        private readonly RedsysRestClientInterface $client,
        private readonly RedsysRefundResponseVerifier $verifier
    ) {
    }

    public static function fromConfiguration(
        RedsysRestConfiguration $configuration,
        ?RedsysRestClientInterface $client = null,
        ?RedsysRestSigner $signer = null
    ): self {
        $signer ??= new RedsysRestSigner();

        return new self(
            new RedsysRefundRequestBuilder($configuration, $signer),
            $client ?? new RedsysRestClient(),
            new RedsysRefundResponseVerifier($configuration, $signer)
        );
    }

    public static function fromSettings(
        RedsysSettings $settings,
        ?RedsysRestClientInterface $client = null,
        ?RedsysRestSigner $signer = null
    ): self {
        return self::fromConfiguration(RedsysRestConfiguration::fromSettings($settings), $client, $signer);
    }

    public function refund(RedsysRefundRequest $request): RedsysRefundResult
    {
        $restRequest = $this->requestBuilder->build($request);
        $response = $this->client->send($restRequest);

        return $this->verifier->verify($request, $response);
    }
}
