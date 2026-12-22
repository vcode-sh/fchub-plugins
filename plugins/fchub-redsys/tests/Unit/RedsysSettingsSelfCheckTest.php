<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Unit;

use FChubRedsys\Gateway\RedsysCallbackUrlProviderInterface;
use FChubRedsys\Gateway\RedsysSettingsSelfCheck;
use FChubRedsys\Gateway\RedsysSettingsSelfCheckHttpClientInterface;
use FChubRedsys\Gateway\RedsysSettingsSelfCheckHttpResponse;
use FChubRedsys\Gateway\RedsysSettingsSelfCheckResult;
use FChubRedsys\Gateway\RedsysSettingsSelfCheckWordPressHttpClient;
use FChubRedsys\Tests\Support\RedsysTestCase;

final class RedsysSettingsSelfCheckTest extends RedsysTestCase
{
    public function testInspectPassesForValidActiveCredentialsAndHttpsCallback(): void
    {
        $report = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect(httpClient: $this->httpClient(405, '{"error":"Method not allowed"}'));

        self::assertFalse($report->hasErrors());
        self::assertSame('success', $report->toValidationResponse()['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_OK, $this->findCheck($report, 'callback_get')['status']);
    }

    public function testInspectRejectsInvalidMerchantCodeTerminalOrWhitespaceInKey(): void
    {
        $report = (new RedsysSettingsSelfCheck(
            $this->makeSettings([
                'test_merchant_code' => 'ABC123456',
                'test_terminal' => '1234',
                'test_signature_key' => 'sq7HjrUOBfKm C576ILgskD5srU870gJ7',
            ]),
            $this->callbackUrlProvider('https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect();

        self::assertTrue($report->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($report, 'merchant_code')['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($report, 'terminal')['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($report, 'signature_key')['status']);

        $zeroTerminalReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(['test_terminal' => '000']),
            $this->callbackUrlProvider('https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect();
        self::assertTrue($zeroTerminalReport->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($zeroTerminalReport, 'terminal')['status']);
    }

    public function testInspectWarnsOnSuspiciouslyShortSignatureKeyAndNonHttpsCallback(): void
    {
        $report = (new RedsysSettingsSelfCheck(
            $this->makeSettings(['test_signature_key' => 'shortkey']),
            $this->callbackUrlProvider('http://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect();

        self::assertFalse($report->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_WARNING, $this->findCheck($report, 'signature_key')['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_WARNING, $this->findCheck($report, 'callback_url')['status']);
    }

    public function testInspectRejectsCallbackUrlExceedingRedsys250CharLimitOrWrongEndpoint(): void
    {
        $tooLong = 'https://shop.example.com/' . str_repeat('segment/', 30) . '?fluent-cart=fct_payment_listener_ipn&method=redsys';
        $longReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider($tooLong)
        ))->inspect();

        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($longReport, 'callback_url')['status']);
        self::assertStringContainsString('SIS0028', $this->findCheck($longReport, 'callback_url')['message']);

        $wrongReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('https://shop.example.com/random-page')
        ))->inspect();

        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($wrongReport, 'callback_url')['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_SKIPPED, $this->findCheck($wrongReport, 'callback_get')['status']);
    }

    public function testInspectFailsWhenCallbackProbeDoesNotReturnExpected405(): void
    {
        $report = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect(httpClient: $this->httpClient(200, 'OK'));

        self::assertTrue($report->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($report, 'callback_get')['status']);
    }

    public function testInspectRejectsNonHttpSchemesAndEmbeddedCredentialsBeforeProbing(): void
    {
        $fileReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('file:///etc/passwd?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect(httpClient: $this->httpClient(405, '{"error":"Method not allowed"}'));

        self::assertTrue($fileReport->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($fileReport, 'callback_url')['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_SKIPPED, $this->findCheck($fileReport, 'callback_get')['status']);

        $credReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('https://user:pass@shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect(httpClient: $this->httpClient(405, '{"error":"Method not allowed"}'));

        self::assertTrue($credReport->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_ERROR, $this->findCheck($credReport, 'callback_url')['status']);
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_SKIPPED, $this->findCheck($credReport, 'callback_get')['status']);

        $this->expectException(\InvalidArgumentException::class);
        (new RedsysSettingsSelfCheckWordPressHttpClient())->get('file:///etc/passwd');
    }

    public function testInspectWarnsOnLocalOrPrivateCallbackHostsWithoutBlocking(): void
    {
        $localhostReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('https://localhost/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect();

        self::assertFalse($localhostReport->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_WARNING, $this->findCheck($localhostReport, 'callback_url')['status']);

        $privateIpReport = (new RedsysSettingsSelfCheck(
            $this->makeSettings(),
            $this->callbackUrlProvider('https://192.168.1.50/?fluent-cart=fct_payment_listener_ipn&method=redsys')
        ))->inspect();

        self::assertFalse($privateIpReport->hasErrors());
        self::assertSame(RedsysSettingsSelfCheckResult::STATUS_WARNING, $this->findCheck($privateIpReport, 'callback_url')['status']);
    }

    private function callbackUrlProvider(string $url): RedsysCallbackUrlProviderInterface
    {
        return new class ($url) implements RedsysCallbackUrlProviderInterface
        {
            public function __construct(private readonly string $url)
            {
            }

            public function getCallbackUrl(): string
            {
                return $this->url;
            }
        };
    }

    private function httpClient(int $statusCode, string $body): RedsysSettingsSelfCheckHttpClientInterface
    {
        return new class ($statusCode, $body) implements RedsysSettingsSelfCheckHttpClientInterface
        {
            public function __construct(
                private readonly int $statusCode,
                private readonly string $body
            ) {
            }

            public function get(string $url, array $args = []): RedsysSettingsSelfCheckHttpResponse
            {
                unset($url, $args);

                return new RedsysSettingsSelfCheckHttpResponse($this->statusCode, $this->body);
            }
        };
    }

    /**
     * @return array{key: string, label: string, status: string, message: string, context: array<string, mixed>}
     */
    private function findCheck(RedsysSettingsSelfCheckResult $report, string $key): array
    {
        foreach ($report->getChecks() as $check) {
            if ($check['key'] === $key) {
                return $check;
            }
        }

        self::fail('Missing self-check entry: ' . $key);
    }
}
