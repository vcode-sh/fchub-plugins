<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Unit;

use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Redirect\RedsysOrderReference;
use FChubRedsys\Redirect\RedsysRedirectSigner;
use FChubRedsys\Redirect\RedsysRedirectVerifier;
use FChubRedsys\Support\RedsysResponseCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedsysSignatureAndProtocolTest extends TestCase
{
    private const TEST_KEY = 'sq7HjrUOBfKmC576ILgskD5srU870gJ7';

    public function testHmacSha512V2MatchesFixedVectorAndVerifiesRoundTrip(): void
    {
        $encoded = RedsysMerchantParameters::encode([
            'DS_MERCHANT_AMOUNT' => '1450',
            'DS_MERCHANT_ORDER' => '2417A91C4D2F',
            'DS_MERCHANT_MERCHANTCODE' => '999008881',
            'DS_MERCHANT_CURRENCY' => '978',
            'DS_MERCHANT_TRANSACTIONTYPE' => '0',
            'DS_MERCHANT_TERMINAL' => '1',
        ]);

        $signature = (new RedsysRedirectSigner())->createSignature(self::TEST_KEY, $encoded, '2417A91C4D2F');

        self::assertSame(
            'sQyLfbeIb0Hm7Nx_h0sXK9tdveBmnl-4CXEWgoey6ILEetnHHKZdl2OQ84kZuTk6xjPYDMEmgVwmaP8Sck-EPw',
            $signature
        );
        self::assertTrue((new RedsysRedirectVerifier())->verify(self::TEST_KEY, $encoded, $signature));
    }

    public function testVerifierRejectsTamperedPayloadSignatureOrWrongKey(): void
    {
        $signer = new RedsysRedirectSigner();
        $verifier = new RedsysRedirectVerifier($signer);

        $encoded = RedsysMerchantParameters::encode([
            'Ds_Order' => '2417A91C4D2F',
            'Ds_Amount' => '1450',
            'Ds_Response' => '0000',
        ]);
        $signature = $signer->createSignature(self::TEST_KEY, $encoded, '2417A91C4D2F');

        $tamperedPayload = RedsysMerchantParameters::encode([
            'Ds_Order' => '2417A91C4D2F',
            'Ds_Amount' => '1',
            'Ds_Response' => '0000',
        ]);

        self::assertFalse($verifier->verify(self::TEST_KEY, $tamperedPayload, $signature));
        self::assertFalse($verifier->verify(self::TEST_KEY, $encoded, $signature . 'x'));
        self::assertFalse($verifier->verify('different-secret-key-1234', $encoded, $signature));
    }

    public function testVerifierNormalizesStandardBase64PaddingAndWhitespaceWhileRejectingTampering(): void
    {
        $signer = new RedsysRedirectSigner();
        $verifier = new RedsysRedirectVerifier($signer);

        $encoded = RedsysMerchantParameters::encode([
            'DS_MERCHANT_AMOUNT' => '1450',
            'DS_MERCHANT_ORDER' => '2417A91C4D2F',
            'DS_MERCHANT_MERCHANTCODE' => '999008881',
            'DS_MERCHANT_CURRENCY' => '978',
            'DS_MERCHANT_TRANSACTIONTYPE' => '0',
            'DS_MERCHANT_TERMINAL' => '1',
        ]);

        // Vector contains both `_` and `-` so standard base64 exercises both `/` and `+` plus `==` padding.
        $base64UrlSignature = $signer->createSignature(self::TEST_KEY, $encoded, '2417A91C4D2F');
        self::assertStringContainsString('_', $base64UrlSignature);
        self::assertStringContainsString('-', $base64UrlSignature);

        $standardBase64 = strtr($base64UrlSignature, '-_', '+/') . '==';
        $urlDecodedSpacesSignature = str_replace('+', ' ', $standardBase64);

        self::assertTrue($verifier->verify(self::TEST_KEY, $encoded, $standardBase64));
        self::assertTrue($verifier->verify(self::TEST_KEY, $encoded, $urlDecodedSpacesSignature));
        self::assertTrue($verifier->verify(self::TEST_KEY, $encoded, "  {$standardBase64}\n"));
        self::assertTrue($verifier->verify(self::TEST_KEY, $encoded, " {$base64UrlSignature}== "));

        $tamperedStandardBase64 = substr($standardBase64, 0, -3) . ($standardBase64[-3] === 'A' ? 'B' : 'A') . '==';
        self::assertFalse($verifier->verify(self::TEST_KEY, $encoded, $tamperedStandardBase64));
        self::assertFalse($verifier->verify(self::TEST_KEY, $encoded, $base64UrlSignature . '==='));
        self::assertFalse($verifier->verify(self::TEST_KEY, $encoded, '   '));
    }

    public function testSignerHandlesShortAndLongKeysPerHmacSha512V2SpecAndRejectsEmptyParameters(): void
    {
        $signer = new RedsysRedirectSigner();
        $encoded = RedsysMerchantParameters::encode([
            'Ds_Order' => '2417A91C4D2F',
            'Ds_Amount' => '1450',
        ]);

        // Keys shorter than 16 bytes are right-padded with ASCII '0' to 16 bytes.
        self::assertSame(
            $signer->createSignature('shortkey00000000', $encoded, '2417A91C4D2F'),
            $signer->createSignature('shortkey', $encoded, '2417A91C4D2F')
        );

        // Keys longer than 16 bytes use the first 16 bytes for AES-128-CBC key diversification.
        self::assertSame(
            $signer->createSignature(substr(self::TEST_KEY, 0, 16), $encoded, '2417A91C4D2F'),
            $signer->createSignature(self::TEST_KEY, $encoded, '2417A91C4D2F')
        );

        $this->expectException(\InvalidArgumentException::class);
        $signer->createSignature(self::TEST_KEY, '   ', '2417A91C4D2F');
    }

    public function testVerifierAcceptsStandardBase64GetParametersWithUrlDecodedSpaces(): void
    {
        $signer = new RedsysRedirectSigner();
        $verifier = new RedsysRedirectVerifier($signer);

        // Payload engineered to produce '+' in standard Base64.
        $rawJson = '{"Ds_Order":"2417A91C4D2F","Ds_Response":"0000","Ds_MerchantData":"?>>?"}';
        $standardBase64Params = base64_encode($rawJson);
        self::assertStringContainsString('+', $standardBase64Params);

        $signature = $signer->createSignature(self::TEST_KEY, $standardBase64Params, '2417A91C4D2F');
        $getQueryDecodedParams = str_replace('+', ' ', $standardBase64Params);

        self::assertTrue($verifier->verify(self::TEST_KEY, $getQueryDecodedParams, $signature));
    }

    public function testSignerAndVerifierSupportValidOrderLengthsCaseSensitivityAndNumericOrders(): void
    {
        $signer = new RedsysRedirectSigner();
        $verifier = new RedsysRedirectVerifier($signer);

        foreach (['0001', '1234ABCD', '2417a91c4d2f'] as $orderReference) {
            $encoded = RedsysMerchantParameters::encode([
                'Ds_Merchant_Order' => $orderReference,
                'Ds_Amount' => '1450',
                'Ds_Response' => '0000',
            ]);
            $signature = $signer->createSignature(self::TEST_KEY, $encoded, $orderReference);

            self::assertTrue($verifier->verify(self::TEST_KEY, $encoded, $signature));
        }

        $numericOrderEncoded = RedsysMerchantParameters::encode([
            'Ds_Order' => 1234,
            'Ds_Amount' => 1450,
            'Ds_Response' => '0000',
        ]);
        $numericOrderSignature = $signer->createSignature(self::TEST_KEY, $numericOrderEncoded, '1234');
        self::assertTrue($verifier->verify(self::TEST_KEY, $numericOrderEncoded, $numericOrderSignature));
    }

    public function testVerifierRejectsNonScalarOrMissingOrderReferenceWithoutWarnings(): void
    {
        $verifier = new RedsysRedirectVerifier();

        $nonScalarPayload = RedsysMerchantParameters::base64UrlEncodeSafe('{"Ds_Order":["1234ABCD"]}');
        try {
            $verifier->verify(self::TEST_KEY, $nonScalarPayload, 'anything');
            self::fail('Expected InvalidArgumentException for non-scalar Ds_Order.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('order reference', strtolower($exception->getMessage()));
        }

        $blankOrderPayload = RedsysMerchantParameters::encode(['Ds_Order' => '   ']);
        $this->expectException(\InvalidArgumentException::class);
        $verifier->verify(self::TEST_KEY, $blankOrderPayload, 'anything');
    }

    public function testMerchantParametersKeepsCallbackUrlsUnescapedAndDecodesSpaces(): void
    {
        $encoded = RedsysMerchantParameters::encode([
            'DS_MERCHANT_URLOK' => 'https://shop.example.test/return/ok',
            'DS_MERCHANT_ORDER' => '2417A91C4D2F',
        ]);

        self::assertStringContainsString(
            '"https://shop.example.test/return/ok"',
            RedsysMerchantParameters::base64UrlDecodeSafe($encoded)
        );

        $rawJson = '{"Ds_Order":"2417A91C4D2F","Ds_Response":"0000"}';
        $standardBase64WithSpaces = str_replace('+', ' ', base64_encode($rawJson));

        $decoded = RedsysMerchantParameters::decode($standardBase64WithSpaces);

        self::assertSame('2417A91C4D2F', $decoded['Ds_Order']);
        self::assertSame('0000', $decoded['Ds_Response']);

        // Nested EMV 3DS objects and UTF-8 strings round-trip cleanly.
        $nestedEncoded = RedsysMerchantParameters::encode([
            'DS_MERCHANT_ORDER' => '2417A91C4D2F',
            'DS_MERCHANT_TITULAR' => 'José María',
            'DS_MERCHANT_EMV3DS' => [
                'protocolVersion' => '2.2.0',
                'threeDSInfo' => 'CardData',
            ],
        ]);
        $nestedDecoded = RedsysMerchantParameters::decode($nestedEncoded);
        self::assertSame('José María', $nestedDecoded['DS_MERCHANT_TITULAR']);
        self::assertSame(['protocolVersion' => '2.2.0', 'threeDSInfo' => 'CardData'], $nestedDecoded['DS_MERCHANT_EMV3DS']);

        // Empty parameter array encodes as a JSON object '{}' rather than '[]'.
        $emptyEncoded = RedsysMerchantParameters::encode([]);
        self::assertSame('{}', RedsysMerchantParameters::base64UrlDecodeSafe($emptyEncoded));
        self::assertSame([], RedsysMerchantParameters::decode($emptyEncoded));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function malformedMerchantParametersProvider(): array
    {
        return [
            'empty payload' => [''],
            'whitespace payload' => ['   '],
            'malformed base64' => ['!!!not-base64!!!'],
            'invalid json' => [RedsysMerchantParameters::base64UrlEncodeSafe('{invalid')],
            'empty json array instead of object' => [RedsysMerchantParameters::base64UrlEncodeSafe('[]')],
            'json list instead of object' => [RedsysMerchantParameters::base64UrlEncodeSafe('["a","b"]')],
            'json scalar' => [RedsysMerchantParameters::base64UrlEncodeSafe('"just-a-string"')],
            'oversized payload' => [str_repeat('A', 65537)],
        ];
    }

    #[DataProvider('malformedMerchantParametersProvider')]
    public function testMerchantParametersRejectsMalformedPayloads(string $payload): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RedsysMerchantParameters::decode($payload);
    }

    public function testBase64UrlDecodeSafeRejectsEmptyInput(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        RedsysMerchantParameters::base64UrlDecodeSafe('   ');
    }

    public function testOrderReferenceMeetsRedsysSpecAndRotatesAcrossRetryAttempts(): void
    {
        $first = RedsysOrderReference::fromTransaction('trx-uuid-101', 101, 0);
        $retry1 = RedsysOrderReference::fromTransaction('trx-uuid-101', 101, 1);
        $retry2 = RedsysOrderReference::fromTransaction('trx-uuid-101', 101, 2);

        foreach ([$first, $retry1, $retry2] as $ref) {
            self::assertTrue(RedsysOrderReference::isValid($ref));
            self::assertMatchesRegularExpression('/^\d{4}[A-Za-z0-9]{0,8}$/', $ref);
            self::assertSame(12, strlen($ref));
        }

        self::assertTrue(RedsysOrderReference::isValid('0001'));
        self::assertTrue(RedsysOrderReference::isValid('2417a91c4d2f'));
        self::assertNotSame($first, $retry1);
        self::assertNotSame($retry1, $retry2);
        self::assertSame($first, RedsysOrderReference::fromTransaction('trx-uuid-101', 101, 0));

        $this->expectException(\InvalidArgumentException::class);
        RedsysOrderReference::fromTransaction('trx-uuid-101', 101, -1);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidOrderReferenceProvider(): array
    {
        return [
            'too short' => ['123'],
            'too long' => ['1234567890123'],
            'non-digit prefix' => ['ABCD12345678'],
            'illegal punctuation' => ['1234-ABC-567'],
            'underscore' => ['1234_ABC567'],
            'space' => ['1234 ABC567'],
            'trailing newline' => ["1234ABCD\n"],
        ];
    }

    #[DataProvider('invalidOrderReferenceProvider')]
    public function testOrderReferenceRejectsInvalidRedsysFormats(string $candidate): void
    {
        self::assertFalse(RedsysOrderReference::isValid($candidate));

        $this->expectException(\InvalidArgumentException::class);
        RedsysOrderReference::assertValid($candidate);
    }

    public function testCurrencyMapHandlesIsoCodesAndZeroDecimalScaling(): void
    {
        self::assertSame('978', RedsysCurrencyMap::toNumericIso('eur'));
        self::assertSame('036', RedsysCurrencyMap::toNumericIso('AUD'));
        self::assertSame('392', RedsysCurrencyMap::toNumericIso('JPY'));

        self::assertFalse(RedsysCurrencyMap::isZeroDecimal('EUR'));
        self::assertFalse(RedsysCurrencyMap::isZeroDecimal('0978'));
        self::assertTrue(RedsysCurrencyMap::isZeroDecimal('JPY'));
        self::assertTrue(RedsysCurrencyMap::isZeroDecimal('392'));
        self::assertTrue(RedsysCurrencyMap::isZeroDecimal('0392'));

        self::assertSame(1450, RedsysCurrencyMap::toWireAmount(1450, 'EUR'));
        self::assertSame(1450, RedsysCurrencyMap::toInternalAmount(1450, 'EUR'));
        self::assertSame(500, RedsysCurrencyMap::toWireAmount(50000, 'JPY'));
        self::assertSame(500, RedsysCurrencyMap::toWireAmount(50000, '0392'));
        self::assertSame(50000, RedsysCurrencyMap::toInternalAmount(500, 'JPY'));
        self::assertSame(50000, RedsysCurrencyMap::toInternalAmount(500, '0392'));

        $this->expectException(\InvalidArgumentException::class);
        RedsysCurrencyMap::toNumericIso('BTC');
    }

    public function testCurrencyMapRefusesThreeDecimalCurrenciesUnsupportedByFluentCartMinorUnitStorage(): void
    {
        foreach (['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'] as $currency) {
            try {
                RedsysCurrencyMap::toNumericIso($currency);
                self::fail("Expected InvalidArgumentException for 3-decimal currency {$currency}.");
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString($currency, $exception->getMessage());
            }
        }
    }

    public function testResponseCodesClassifyAuthorisationsCancellationsRefundsDeclinesAndSisErrors(): void
    {
        self::assertTrue(RedsysResponseCodes::isPaymentAuthorised('0000'));
        self::assertTrue(RedsysResponseCodes::isPaymentAuthorised('0'));
        self::assertTrue(RedsysResponseCodes::isPaymentAuthorised('0099'));
        self::assertFalse(RedsysResponseCodes::isPaymentAuthorised('0100'));
        self::assertFalse(RedsysResponseCodes::isPaymentAuthorised('0400'));
        self::assertFalse(RedsysResponseCodes::isPaymentAuthorised('0900'));
        self::assertFalse(RedsysResponseCodes::isPaymentAuthorised('00000'));
        self::assertFalse(RedsysResponseCodes::isPaymentAuthorised('SIS0042'));

        self::assertTrue(RedsysResponseCodes::isRefundAuthorised('0900'));
        self::assertTrue(RedsysResponseCodes::isRefundAuthorised('900'));
        self::assertFalse(RedsysResponseCodes::isRefundAuthorised('0000'));
        self::assertFalse(RedsysResponseCodes::isRefundAuthorised('0400'));

        self::assertTrue(RedsysResponseCodes::isCancellationAuthorised('0400'));
        self::assertTrue(RedsysResponseCodes::isCancellationAuthorised('400'));
        self::assertFalse(RedsysResponseCodes::isCancellationAuthorised('0000'));
        self::assertFalse(RedsysResponseCodes::isCancellationAuthorised('0900'));

        self::assertStringContainsString('Insufficient funds', RedsysResponseCodes::describe('0116'));
        self::assertStringContainsString('Insufficient funds', RedsysResponseCodes::describe('116'));
        self::assertStringContainsString('Refund or confirmation authorised', RedsysResponseCodes::describe('900'));
        self::assertStringContainsString('Cancellation authorised', RedsysResponseCodes::describe('0400'));
        self::assertStringContainsString('3D Secure', RedsysResponseCodes::describe('9104'));
        self::assertStringContainsString('Card does not exist', RedsysResponseCodes::describe('9093'));
        self::assertStringContainsString('international', RedsysResponseCodes::describe('9094'));
        self::assertStringContainsString('cancelled', RedsysResponseCodes::describe('9915'));
        self::assertStringContainsString('same card', RedsysResponseCodes::describe('9997'));
        self::assertStringContainsString('SIS0014', RedsysResponseCodes::describe('SIS0014'));
        self::assertStringContainsString('deactivated', RedsysResponseCodes::describe('SIS0028'));
        self::assertStringContainsString('SIS0043', RedsysResponseCodes::describe('SIS0043'));
        self::assertStringContainsString('SIS0051', RedsysResponseCodes::describe('SIS0051'));
        self::assertStringContainsString('SIS0077', RedsysResponseCodes::describe('SIS0077'));
        self::assertStringContainsString('SIS0214', RedsysResponseCodes::describe('SIS0214'));
        self::assertStringContainsString('3D Secure', RedsysResponseCodes::describe('SIS0218'));
        self::assertStringContainsString('check-digit', RedsysResponseCodes::describe('SIS0253'));
        self::assertStringContainsString('Ds_SignatureVersion', RedsysResponseCodes::describe('SIS0429'));
        self::assertStringContainsString('Base64-decode', RedsysResponseCodes::describe('SIS0430'));
        self::assertStringContainsString('JSON', RedsysResponseCodes::describe('SIS0431'));
        self::assertStringContainsString('FUC', RedsysResponseCodes::describe('SIS0432'));
        self::assertStringContainsString('terminal', RedsysResponseCodes::describe('SIS0433'));
        self::assertStringContainsString('Ds_Merchant_Order', RedsysResponseCodes::describe('SIS0434'));
        self::assertStringContainsString('0499', RedsysResponseCodes::describe('0499'));

        self::assertTrue(RedsysResponseCodes::isRecoverableDecline('0116'));
        self::assertTrue(RedsysResponseCodes::isRecoverableDecline('0909'));
        self::assertTrue(RedsysResponseCodes::isRecoverableDecline('9997'));
        self::assertFalse(RedsysResponseCodes::isRecoverableDecline('0101'));
        self::assertFalse(RedsysResponseCodes::isRecoverableDecline('SIS0042'));
    }
}
