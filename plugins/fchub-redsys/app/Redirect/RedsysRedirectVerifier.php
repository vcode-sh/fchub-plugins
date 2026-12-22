<?php

declare(strict_types=1);

namespace FChubRedsys\Redirect;

final class RedsysRedirectVerifier
{
    public function __construct(private readonly RedsysRedirectSigner $signer = new RedsysRedirectSigner())
    {
    }

    public function verify(string $signatureKey, string $merchantParameters, string $receivedSignature): bool
    {
        $normalizedParameters = str_replace(' ', '+', trim($merchantParameters));
        $payload = RedsysMerchantParameters::decode($normalizedParameters);
        $orderReference = self::extractOrderReference($payload);

        $expectedSignature = $this->signer->createSignature($signatureKey, $normalizedParameters, $orderReference);
        $normalizedSignature = self::normalizeSignature($receivedSignature);

        return hash_equals($expectedSignature, $normalizedSignature);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function extractOrderReference(array $payload): string
    {
        foreach (['Ds_Order', 'DS_ORDER', 'DS_MERCHANT_ORDER', 'Ds_Merchant_Order'] as $key) {
            if (!array_key_exists($key, $payload) || $payload[$key] === null) {
                continue;
            }

            $rawValue = $payload[$key];
            if (!is_string($rawValue) && !is_int($rawValue)) {
                throw new \InvalidArgumentException('Invalid Redsys order reference in merchant parameters.');
            }

            $candidate = trim((string) $rawValue);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        throw new \InvalidArgumentException('Missing Redsys order reference in merchant parameters.');
    }

    private static function normalizeSignature(string $signature): string
    {
        $normalized = strtr(trim($signature), '+/ ', '-_-');

        return preg_replace('/={1,2}\z/', '', $normalized) ?? $normalized;
    }
}
