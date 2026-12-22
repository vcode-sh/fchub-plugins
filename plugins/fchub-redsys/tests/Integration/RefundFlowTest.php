<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Integration;

use FChubRedsys\Gateway\RedsysRefundAttemptLock;
use FChubRedsys\Gateway\RedsysRefundContext;
use FChubRedsys\Gateway\RedsysRefundProcessor;
use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Redirect\RedsysMerchantParameters;
use FChubRedsys\Rest\RedsysRefundRequest;
use FChubRedsys\Rest\RedsysRefundResponseVerifier;
use FChubRedsys\Rest\RedsysRefundService;
use FChubRedsys\Rest\RedsysRestClientInterface;
use FChubRedsys\Rest\RedsysRestConfiguration;
use FChubRedsys\Rest\RedsysRestHttpResponse;
use FChubRedsys\Rest\RedsysRestRequest;
use FChubRedsys\Rest\RedsysRestResponseException;
use FChubRedsys\Rest\RedsysRestSigner;
use FChubRedsys\Rest\RedsysRestTransportException;
use FChubRedsys\Support\Constants;
use FChubRedsys\Tests\Support\RedsysTestCase;

final class RefundFlowTest extends RedsysTestCase
{
    public function testRefundAcceptsAlphanumericAndOmittedAuthCodesNewRefundAuthCodeAndJpyScaling(): void
    {
        $settings = $this->makeSettings(['enable_refunds' => 'yes']);
        $captured = [];

        $processor = $this->makeProcessor($settings, function (
            RedsysRestConfiguration $config,
            array $reqPayload
        ) use (&$captured): RedsysRestHttpResponse {
            $captured[] = $reqPayload;

            return $this->signedRefundResponse($config, [
                'Ds_Order' => (string) $reqPayload['DS_MERCHANT_ORDER'],
                'Ds_Amount' => (string) $reqPayload['DS_MERCHANT_AMOUNT'],
                'Ds_Currency' => (string) $reqPayload['DS_MERCHANT_CURRENCY'],
                'Ds_Response' => '0900',
                'Ds_MerchantCode' => $config->merchantCode(),
                'Ds_Terminal' => $config->terminal(),
                'Ds_AuthorisationCode' => 'RF98A1',
                'Ds_TransactionType' => '3',
            ]);
        });

        // 1. Partial refund with alphanumeric original auth code; Redsys responds with a new refund auth code.
        $eurOrder = $this->makeOrder(['id' => 401]);
        $eurTx = $this->makeTransaction($eurOrder, [
            'uuid' => 'trx-refund-alnum',
            'vendor_charge_id' => '2417A91C4D2F',
            'total' => 1450,
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                Constants::META_AUTH_CODE => 'AUTH42',
            ],
        ]);
        self::assertNull($processor->process($eurTx, 500));
        self::assertSame('500', $captured[0]['DS_MERCHANT_AMOUNT']);
        self::assertSame('AUTH42', $captured[0]['DS_MERCHANT_AUTHORISATIONCODE']);

        // 2. Refund without stored auth code.
        $noAuthTx = $this->makeTransaction($eurOrder, [
            'uuid' => 'trx-refund-noauth',
            'vendor_charge_id' => '2417A91C4D30',
            'total' => 1450,
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        self::assertNull($processor->process($noAuthTx, 1450));
        self::assertArrayNotHasKey('DS_MERCHANT_AUTHORISATIONCODE', $captured[1]);

        // 3. JPY zero-decimal refund scales 50000 internal -> 500 wire.
        $jpyOrder = $this->makeOrder(['id' => 402, 'currency' => 'JPY', 'total_amount' => 50000]);
        $jpyTx = $this->makeTransaction($jpyOrder, [
            'uuid' => 'trx-refund-jpy',
            'currency' => 'JPY',
            'total' => 50000,
            'vendor_charge_id' => '2417A91C4D31',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        self::assertNull($processor->process($jpyTx, 50000));
        self::assertSame('392', $captured[2]['DS_MERCHANT_CURRENCY']);
        self::assertSame('500', $captured[2]['DS_MERCHANT_AMOUNT']);
    }

    public function testRefundGuardsPreventOverRefundDisabledRefundsConcurrentAndDuplicateCharges(): void
    {
        $order = $this->makeOrder(['id' => 403]);
        $tx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-guards',
            'vendor_charge_id' => '2417A91C4D32',
            'total' => 1450,
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                'refunded_total' => 1000,
            ],
        ]);

        // Disabled in settings.
        $disabledProcessor = $this->makeProcessor($this->makeSettings(['enable_refunds' => 'no']), static function (): RedsysRestHttpResponse {
            self::fail('Should not call Redsys when refunds are disabled.');
        });
        $disabledResult = $disabledProcessor->process($tx, 450);
        self::assertInstanceOf(\WP_Error::class, $disabledResult);
        self::assertSame('fchub_redsys_refund_disabled', $disabledResult->get_error_code());

        $calls = 0;
        $processor = $this->makeProcessor($this->makeSettings(['enable_refunds' => 'yes']), function (
            RedsysRestConfiguration $config,
            array $reqPayload
        ) use (&$calls): RedsysRestHttpResponse {
            ++$calls;

            return $this->signedRefundResponse($config, [
                'Ds_Order' => (string) $reqPayload['DS_MERCHANT_ORDER'],
                'Ds_Amount' => (string) $reqPayload['DS_MERCHANT_AMOUNT'],
                'Ds_Currency' => (string) $reqPayload['DS_MERCHANT_CURRENCY'],
                'Ds_Response' => '0900',
                'Ds_MerchantCode' => $config->merchantCode(),
                'Ds_Terminal' => $config->terminal(),
            ]);
        });

        // Exceeds remaining balance (450 remaining).
        self::assertInstanceOf(\WP_Error::class, $processor->process($tx, 500));
        self::assertSame(0, $calls);

        // Concurrent lock blocks parallel refund.
        $lock = new RedsysRefundAttemptLock();
        self::assertTrue($lock->acquire($tx));
        self::assertInstanceOf(\WP_Error::class, $processor->process($tx, 450));
        self::assertSame(0, $calls);
        $lock->release($tx);

        // First refund succeeds; identical duplicate is blocked by ledger.
        self::assertNull($processor->process($tx, 450));
        self::assertSame(1, $calls);
        self::assertInstanceOf(\WP_Error::class, $processor->process($tx, 450));
        self::assertSame(1, $calls);
    }

    public function testRepeatedEqualAmountPartialRefundsSucceedAfterRemainingBalanceUpdatesAndPreserveCase(): void
    {
        $order = $this->makeOrder(['id' => 405, 'total_amount' => 1500]);
        $tx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-partial-equal',
            'vendor_charge_id' => '2417a91c4d2f',
            'total' => 1500,
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417a91c4d2f',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                'refunded_total' => 0,
            ],
        ]);

        $captured = [];
        $processor = $this->makeProcessor($this->makeSettings(['enable_refunds' => 'yes']), function (
            RedsysRestConfiguration $config,
            array $reqPayload
        ) use (&$captured): RedsysRestHttpResponse {
            $captured[] = $reqPayload;

            return $this->signedRefundResponse($config, [
                'Ds_Order' => (string) $reqPayload['DS_MERCHANT_ORDER'],
                'Ds_Amount' => (string) $reqPayload['DS_MERCHANT_AMOUNT'],
                'Ds_Currency' => (string) $reqPayload['DS_MERCHANT_CURRENCY'],
                'Ds_Response' => '0900',
                'Ds_MerchantCode' => $config->merchantCode(),
                'Ds_Terminal' => $config->terminal(),
                'Ds_TransactionType' => '3',
            ]);
        });

        // First partial refund of 500 succeeds and preserves lowercase Ds_Order for AES key derivation.
        self::assertNull($processor->process($tx, 500));
        self::assertCount(1, $captured);
        self::assertSame('2417a91c4d2f', $captured[0]['DS_MERCHANT_ORDER']);

        // Immediate duplicate replay before refunded_total updates is still blocked.
        self::assertInstanceOf(\WP_Error::class, $processor->process($tx, 500));
        self::assertCount(1, $captured);

        // Once FluentCart persists the first refund (refunded_total = 500), a second 500 partial refund succeeds.
        $tx->meta['refunded_total'] = 500;
        self::assertNull($processor->process($tx, 500));
        self::assertCount(2, $captured);
    }

    public function testSisErrorAndBankDeclineAllowRetryWhileTransportUnknownBlocksDoubleRefund(): void
    {
        $order = $this->makeOrder(['id' => 404]);
        $settings = $this->makeSettings(['enable_refunds' => 'yes']);

        // 1. Pre-bank SIS0214 rejection is retryable and returns clear explanation.
        $sisTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-sis',
            'vendor_charge_id' => '2417A91C4D33',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $sisCalls = 0;
        $sisProcessor = $this->makeProcessor($settings, static function () use (&$sisCalls): RedsysRestHttpResponse {
            ++$sisCalls;

            return new RedsysRestHttpResponse(200, '{"errorCode":"SIS0214"}');
        });
        $firstSis = $sisProcessor->process($sisTx, 1450);
        $secondSis = $sisProcessor->process($sisTx, 1450);
        self::assertInstanceOf(\WP_Error::class, $firstSis);
        self::assertSame('fchub_redsys_refund_error', $firstSis->get_error_code());
        self::assertStringContainsString('SIS0214', $firstSis->get_error_message());
        self::assertSame(2, $sisCalls);

        // 2. Bank decline 0950 is retryable and includes human explanation.
        $declinedTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-0950',
            'vendor_charge_id' => '2417A91C4D34',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $declineProcessor = $this->makeProcessor($settings, fn (
            RedsysRestConfiguration $config,
            array $reqPayload
        ): RedsysRestHttpResponse => $this->signedRefundResponse($config, [
            'Ds_Order' => (string) $reqPayload['DS_MERCHANT_ORDER'],
            'Ds_Amount' => (string) $reqPayload['DS_MERCHANT_AMOUNT'],
            'Ds_Currency' => (string) $reqPayload['DS_MERCHANT_CURRENCY'],
            'Ds_Response' => '0950',
            'Ds_MerchantCode' => $config->merchantCode(),
            'Ds_Terminal' => $config->terminal(),
        ]));
        $declineResult = $declineProcessor->process($declinedTx, 1450);
        self::assertInstanceOf(\WP_Error::class, $declineResult);
        self::assertStringContainsString('0950', $declineResult->get_error_message());
        self::assertStringContainsString('not permitted', $declineResult->get_error_message());

        // 3. Transport failure marks outcome unknown and blocks automatic duplicate refund.
        $timeoutTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-timeout',
            'vendor_charge_id' => '2417A91C4D35',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $timeoutCalls = 0;
        $timeoutProcessor = $this->makeProcessor($settings, static function () use (&$timeoutCalls): RedsysRestHttpResponse {
            ++$timeoutCalls;

            throw new RedsysRestTransportException('cURL timeout');
        });
        $firstTimeout = $timeoutProcessor->process($timeoutTx, 1450);
        $secondTimeout = $timeoutProcessor->process($timeoutTx, 1450);
        self::assertInstanceOf(\WP_Error::class, $firstTimeout);
        self::assertSame('fchub_redsys_refund_unknown', $firstTimeout->get_error_code());
        self::assertInstanceOf(\WP_Error::class, $secondTimeout);
        self::assertSame(1, $timeoutCalls);
    }

    public function testRefundResponseVerifierRejectsTamperedSignatureWrongHttpStatusAndFieldMismatches(): void
    {
        $config = new RedsysRestConfiguration('999008881', '1', 'sq7HjrUOBfKmC576ILgskD5srU870gJ7');
        $verifier = new RedsysRefundResponseVerifier($config);
        $request = new RedsysRefundRequest('2417A91C4D2F', 1450, 'EUR');

        $basePayload = [
            'Ds_Order' => '2417A91C4D2F',
            'Ds_Amount' => '000000001450',
            'Ds_Currency' => '978',
            'Ds_Response' => '0900',
            'Ds_MerchantCode' => '999008881',
            'Ds_Terminal' => '1',
            'Ds_TransactionType' => '3',
        ];

        $tamperedResponse = $this->signedRefundResponse($config, $basePayload);
        $tamperedBody = json_decode($tamperedResponse->body(), true, 512, JSON_THROW_ON_ERROR);
        $tamperedBody['Ds_Signature'] = substr((string) $tamperedBody['Ds_Signature'], 0, -2) . 'XX';

        $badCases = [
            'non-2xx HTTP' => $this->signedRefundResponse($config, $basePayload, 502),
            'tampered signature' => new RedsysRestHttpResponse(200, json_encode($tamperedBody, JSON_THROW_ON_ERROR)),
            'wrong order' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_Order' => '2417A91C4D99'])),
            'wrong amount' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_Amount' => '000000000100'])),
            'wrong currency' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_Currency' => '840'])),
            'wrong merchant' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_MerchantCode' => '111111111'])),
            'wrong terminal' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_Terminal' => '9'])),
            'wrong tx type 0' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_TransactionType' => '0'])),
            'pre-auth capture tx type 2' => $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_TransactionType' => '2'])),
        ];

        foreach ($badCases as $label => $response) {
            try {
                $verifier->verify($request, $response);
                self::fail("Expected verifier to reject case: {$label}");
            } catch (RedsysRestResponseException) {
                self::assertTrue(true);
            }
        }

        // Payment approval code 0000 is NOT a refund approval (only 0900 is).
        $paymentCodeResult = $verifier->verify(
            $request,
            $this->signedRefundResponse($config, array_merge($basePayload, ['Ds_Response' => '0000']))
        );
        self::assertFalse($paymentCodeResult->isSuccessful());
    }

    public function testRestEndpointsOrderLengthsBase64VariantsAndNestedEmvFields(): void
    {
        $testConfig = new RedsysRestConfiguration('999008881', '1', 'sq7HjrUOBfKmC576ILgskD5srU870gJ7', false);
        $liveConfig = new RedsysRestConfiguration('999008881', '1', 'sq7HjrUOBfKmC576ILgskD5srU870gJ7', true);

        self::assertSame('https://sis-t.redsys.es:25443/sis/rest/trataPeticionREST', $testConfig->endpoint());
        self::assertSame('https://sis.redsys.es/sis/rest/trataPeticionREST', $liveConfig->endpoint());

        $signer = new RedsysRestSigner();
        $verifier = new RedsysRefundResponseVerifier($testConfig, $signer);

        // Verify 4, 8, and 12-char order references with standard Base64 (+/ and =) and nested Ds_EMV3DS / null auth code.
        foreach (['1234', '1234ABCD', '2417A91C4D2F'] as $orderRef) {
            $request = new RedsysRefundRequest($orderRef, 500, 'EUR');
            $payload = [
                'Ds_Order' => $orderRef,
                'Ds_Amount' => '500',
                'Ds_Currency' => '978',
                'Ds_Response' => '0900',
                'Ds_MerchantCode' => '0999008881',
                'Ds_Terminal' => '001',
                'Ds_TransactionType' => '3',
                'Ds_AuthorisationCode' => null,
                'Ds_EMV3DS' => ['protocolVersion' => '2.2.0'],
            ];
            $encoded = RedsysMerchantParameters::encode($payload);
            $urlSafeSignature = $signer->signResponse($testConfig->signatureKey(), $encoded, $orderRef);
            $standardBase64Signature = strtr($urlSafeSignature, '-_', '+/') . '==';

            $response = new RedsysRestHttpResponse(200, json_encode([
                'Ds_SignatureVersion' => $testConfig->signatureVersion(),
                'Ds_MerchantParameters' => $encoded,
                'Ds_Signature' => $standardBase64Signature,
            ], JSON_THROW_ON_ERROR));

            $result = $verifier->verify($request, $response);
            self::assertTrue($result->isSuccessful());
            self::assertSame($orderRef, $result->orderReference());
            self::assertSame(500, $result->amount());
            self::assertNull($result->authorisationCode());
        }

        // All-zero numeric currency and 4-digit non-zero-padded numeric currency must be rejected.
        foreach (['000', '1234'] as $badCurrency) {
            try {
                new RedsysRefundRequest('2417A91C4D2F', 500, $badCurrency);
                self::fail("Expected invalid currency to be rejected: {$badCurrency}");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testDeclinedRefundWithPlusPlaceholderAuthCodeUnconfirmedTxJpyFractionAndLockReleaseOnRuntimeException(): void
    {
        $settings = $this->makeSettings(['enable_refunds' => 'yes']);
        $order = $this->makeOrder(['id' => 406]);

        // 1. Declined refund carrying Redsys's "++++++" auth code placeholder is parsed as retryable rejection, not unknown.
        $declinedTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-plus-placeholder',
            'vendor_charge_id' => '2417A91C4D60',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
                Constants::META_NOTIFICATION_SNAPSHOT => [
                    'Ds_MerchantCode' => '0999008881',
                    'Ds_Terminal' => '001',
                ],
            ],
        ]);
        $declineCalls = 0;
        $declineProcessor = $this->makeProcessor($settings, function (
            RedsysRestConfiguration $config,
            array $reqPayload
        ) use (&$declineCalls): RedsysRestHttpResponse {
            ++$declineCalls;

            return $this->signedRefundResponse($config, [
                'Ds_Order' => (string) $reqPayload['DS_MERCHANT_ORDER'],
                'Ds_Amount' => (string) $reqPayload['DS_MERCHANT_AMOUNT'],
                'Ds_Currency' => (string) $reqPayload['DS_MERCHANT_CURRENCY'],
                'Ds_Response' => '0950',
                'Ds_MerchantCode' => $config->merchantCode(),
                'Ds_Terminal' => $config->terminal(),
                'Ds_AuthorisationCode' => $declineCalls === 1 ? '++++++' : '%2B%2B%2B%2B%2B%2B',
                'Ds_TransactionType' => '3',
            ]);
        });
        $firstDecline = $declineProcessor->process($declinedTx, 500);
        $secondDecline = $declineProcessor->process($declinedTx, 500);
        self::assertInstanceOf(\WP_Error::class, $firstDecline);
        self::assertSame('fchub_redsys_refund_error', $firstDecline->get_error_code());
        self::assertStringContainsString('0950', $firstDecline->get_error_message());
        self::assertInstanceOf(\WP_Error::class, $secondDecline);
        self::assertSame(2, $declineCalls);

        // 2. Unconfirmed transaction (empty vendor_charge_id) is refused even when checkout handoff context exists.
        $unconfirmedTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-unconfirmed',
            'vendor_charge_id' => '',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417A91C4D61',
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $unconfirmedResult = $declineProcessor->process($unconfirmedTx, 500);
        self::assertInstanceOf(\WP_Error::class, $unconfirmedResult);
        self::assertStringContainsString('not been confirmed', $unconfirmedResult->get_error_message());
        self::assertSame(2, $declineCalls);

        // 3. Fractional zero-decimal JPY amount (150 = 1.50 JPY) is rejected instead of rounding.
        $jpyTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-jpy-fraction',
            'currency' => 'JPY',
            'total' => 50000,
            'vendor_charge_id' => '2417A91C4D62',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $fractionResult = $declineProcessor->process($jpyTx, 150);
        self::assertInstanceOf(\WP_Error::class, $fractionResult);
        self::assertSame('fchub_redsys_refund_error', $fractionResult->get_error_code());
        self::assertSame(2, $declineCalls);

        // 4. Unexpected RuntimeException inside refund service still releases the attempt lock.
        $crashTx = $this->makeTransaction($order, [
            'uuid' => 'trx-refund-crash-lock',
            'vendor_charge_id' => '2417A91C4D63',
            'meta' => [
                Constants::META_PAYMENT_MODE => 'test',
                Constants::META_MERCHANT_CODE => '999008881',
                Constants::META_TERMINAL => '1',
            ],
        ]);
        $lock = new RedsysRefundAttemptLock();
        $crashingProcessor = new RedsysRefundProcessor(
            $settings,
            static function (): never {
                throw new \RuntimeException('Simulated signer failure');
            },
            $lock
        );
        try {
            $crashingProcessor->process($crashTx, 500);
            self::fail('Expected RuntimeException to propagate.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Simulated signer failure', $exception->getMessage());
        }
        self::assertFalse($lock->isLocked($crashTx));
    }

    /**
     * @param callable(RedsysRestConfiguration, array<string, mixed>): RedsysRestHttpResponse $responder
     */
    private function makeProcessor(RedsysSettings $settings, callable $responder): RedsysRefundProcessor
    {
        return new RedsysRefundProcessor(
            $settings,
            static function (RedsysRefundContext $context) use ($settings, $responder): RedsysRefundService {
                $config = new RedsysRestConfiguration(
                    $context->merchantCode(),
                    $context->terminal(),
                    $settings->getSignatureKeyForMode($context->mode()),
                    $context->mode() !== 'test'
                );

                return RedsysRefundService::fromConfiguration(
                    $config,
                    new class ($config, $responder) implements RedsysRestClientInterface {
                        /** @var callable(RedsysRestConfiguration, array<string, mixed>): RedsysRestHttpResponse */
                        private $responder;

                        public function __construct(
                            private readonly RedsysRestConfiguration $config,
                            callable $responder
                        ) {
                            $this->responder = $responder;
                        }

                        public function send(RedsysRestRequest $request): RedsysRestHttpResponse
                        {
                            $payload = RedsysMerchantParameters::decode($request->merchantParameters());

                            return ($this->responder)($this->config, $payload);
                        }
                    }
                );
            }
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function signedRefundResponse(
        RedsysRestConfiguration $config,
        array $payload,
        int $statusCode = 200
    ): RedsysRestHttpResponse {
        $encoded = RedsysMerchantParameters::encode($payload);
        $signature = (new RedsysRestSigner())->signResponse(
            $config->signatureKey(),
            $encoded,
            (string) $payload['Ds_Order']
        );

        return new RedsysRestHttpResponse($statusCode, json_encode([
            'Ds_SignatureVersion' => $config->signatureVersion(),
            'Ds_MerchantParameters' => $encoded,
            'Ds_Signature' => $signature,
        ], JSON_THROW_ON_ERROR));
    }
}
