<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Unit;

use FChubRedsys\Rest\RedsysRestConfiguration;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Tests\Support\RedsysTestCase;

final class RedsysStoredCredentialProtectionTest extends RedsysTestCase
{
    public function testProtectsCredentialAtRestAndUnsealsWithMatchingBinding(): void
    {
        $credential = new RedsysStoredCredential('card-token-901', 'cof-tx-901', '1228');
        $binding = [
            'scope' => 'subscription',
            'subscription_id' => '42',
            'mode' => 'test',
            'merchant_code' => '999008881',
            'terminal' => '1',
        ];

        $protected = $credential->toArrayForBinding($binding);

        self::assertArrayHasKey('redsys_protected_version', $protected);
        self::assertArrayNotHasKey('redsys_merchant_identifier', $protected);
        self::assertStringNotContainsString('card-token-901', json_encode($protected, JSON_THROW_ON_ERROR));

        $unsealed = RedsysStoredCredential::fromProtectedArrayForBinding($protected, $binding);

        self::assertSame('card-token-901', $unsealed->merchantIdentifier());
        self::assertSame('cof-tx-901', $unsealed->cofTransactionId());
        self::assertSame('1228', $unsealed->expiryDate());
    }

    public function testRejectsCredentialTransferredToDifferentSubscriptionOrTamperedCiphertext(): void
    {
        $credential = new RedsysStoredCredential('card-token-901', 'cof-tx-901', '1228');
        $originalBinding = [
            'scope' => 'subscription',
            'subscription_id' => '42',
            'mode' => 'test',
        ];
        $protected = $credential->toArrayForBinding($originalBinding);

        try {
            RedsysStoredCredential::fromProtectedArrayForBinding($protected, [
                'scope' => 'subscription',
                'subscription_id' => '99',
                'mode' => 'test',
            ]);
            self::fail('Expected cross-subscription binding mismatch to fail.');
        } catch (\InvalidArgumentException | \RuntimeException) {
            self::assertTrue(true);
        }

        $tampered = $protected;
        $tampered['redsys_payload'] = substr((string) ($tampered['redsys_payload'] ?? ''), 0, -2) . 'AA';

        $this->expectException(\Throwable::class);
        RedsysStoredCredential::fromProtectedArrayForBinding($tampered, $originalBinding);
    }

    public function testStrictProtectedReadRejectsLegacyPlaintextFormat(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RedsysStoredCredential::fromProtectedArray([
            'redsys_merchant_identifier' => 'legacy-token',
            'redsys_cof_txnid' => 'cof-legacy',
        ]);
    }

    public function testNormalisesBlankOptionalFieldsAndRejectsBlankMerchantIdentifier(): void
    {
        $credential = RedsysStoredCredential::fromNotificationPayload([
            'Ds_Merchant_Identifier' => ' card-token-2 ',
            'Ds_Merchant_Cof_Txnid' => '   ',
            'Ds_ExpiryDate' => '',
        ]);

        self::assertSame('card-token-2', $credential->merchantIdentifier());
        self::assertNull($credential->cofTransactionId());
        self::assertNull($credential->expiryDate());

        $this->expectException(\InvalidArgumentException::class);
        new RedsysStoredCredential(" \t ");
    }

    public function testRejectsTruncatedGcmTagInvalidIvLengthAndMalformedVersion(): void
    {
        $credential = new RedsysStoredCredential(' card-token-902 ', ' cof-tx-902 ', ' 1230 ');
        self::assertSame('card-token-902', $credential->merchantIdentifier());
        self::assertSame('cof-tx-902', $credential->cofTransactionId());
        self::assertSame('1230', $credential->expiryDate());

        $protected = $credential->toArray();

        $truncatedTag = $protected;
        $truncatedTag['redsys_tag'] = base64_encode(substr((string) base64_decode((string) $protected['redsys_tag'], true), 0, 8));

        $shortIv = $protected;
        $shortIv['redsys_iv'] = base64_encode('short');

        $badVersion = $protected;
        $badVersion['redsys_protected_version'] = '2abc';

        $nonStringCipher = $protected;
        $nonStringCipher['redsys_cipher'] = ['aes-256-gcm'];

        foreach ([$truncatedTag, $shortIv, $badVersion, $nonStringCipher] as $payload) {
            try {
                RedsysStoredCredential::fromProtectedArray($payload);
                self::fail('Expected malformed protected credential payload to be rejected.');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testDebugInfoRedactsPlaintextTokensAndSignatureKeys(): void
    {
        $credential = new RedsysStoredCredential('secret-token-xyz', 'secret-cof-xyz', '1230');
        $credentialDebug = json_encode($credential->__debugInfo(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('secret-token-xyz', $credentialDebug);
        self::assertStringNotContainsString('secret-cof-xyz', $credentialDebug);

        $restConfig = new RedsysRestConfiguration('999008881', '1', 'sq7HjrUOBfKmC576ILgskD5srU870gJ7');
        $configDebug = json_encode($restConfig->__debugInfo(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('sq7HjrUOBfKmC576ILgskD5srU870gJ7', $configDebug);

        $context = new RedsysMitRenewalContext(
            'sub-99',
            '2417A91C4D99',
            1900,
            'EUR',
            'Renewal',
            1,
            'test',
            '999008881',
            '1',
            'sq7HjrUOBfKmC576ILgskD5srU870gJ7'
        );
        $contextDebug = json_encode($context->__debugInfo(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('sq7HjrUOBfKmC576ILgskD5srU870gJ7', $contextDebug);
    }
}
