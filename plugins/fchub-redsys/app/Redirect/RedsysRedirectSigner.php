<?php

declare(strict_types=1);

namespace FChubRedsys\Redirect;

final class RedsysRedirectSigner
{
    public function createSignature(string $signatureKey, string $merchantParameters, string $orderReference): string
    {
        $signatureKey = trim($signatureKey);
        $orderReference = trim($orderReference);

        if ($signatureKey === '') {
            throw new \InvalidArgumentException('Redsys signature key is required.');
        }

        if (trim($merchantParameters) === '') {
            throw new \InvalidArgumentException('Redsys merchant parameters are required.');
        }

        RedsysOrderReference::assertValid($orderReference);

        $diversifiedKey = $this->encryptOrderReference($orderReference, $signatureKey);
        $mac = hash_hmac('sha512', $merchantParameters, $diversifiedKey, true);

        return RedsysMerchantParameters::base64UrlEncodeSafe($mac);
    }

    private function encryptOrderReference(string $orderReference, string $signatureKey): string
    {
        $fixedKey = str_pad(substr($signatureKey, 0, 16), 16, '0');
        $encrypted = openssl_encrypt(
            $orderReference,
            'aes-128-cbc',
            $fixedKey,
            OPENSSL_RAW_DATA,
            str_repeat("\0", 16)
        );

        if ($encrypted === false) {
            throw new \RuntimeException('Failed to derive Redsys diversified signature key.');
        }

        return base64_encode($encrypted);
    }
}
