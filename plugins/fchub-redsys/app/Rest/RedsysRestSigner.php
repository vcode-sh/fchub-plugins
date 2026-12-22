<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Redirect\RedsysRedirectSigner;
use FChubRedsys\Redirect\RedsysRedirectVerifier;

final class RedsysRestSigner
{
    public function __construct(
        private readonly RedsysRedirectSigner $signer = new RedsysRedirectSigner(),
        private readonly RedsysRedirectVerifier $verifier = new RedsysRedirectVerifier()
    ) {
    }

    public function sign(string $signatureKey, string $merchantParameters, string $orderReference): string
    {
        return $this->signer->createSignature($signatureKey, $merchantParameters, $orderReference);
    }

    public function verify(string $signatureKey, string $merchantParameters, string $signature): bool
    {
        return $this->verifier->verify($signatureKey, $merchantParameters, $signature);
    }

    public function signResponse(string $signatureKey, string $merchantParameters, string $orderReference): string
    {
        return $this->signer->createSignature($signatureKey, $merchantParameters, $orderReference);
    }
}
