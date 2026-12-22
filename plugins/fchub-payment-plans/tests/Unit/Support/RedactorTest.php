<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use FChubPaymentPlans\Support\Redactor;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class RedactorTest extends PluginTestCase
{
    public function testRedactsSensitiveKeysRecursivelyRegardlessOfCaseOrSeparator(): void
    {
        $redactor = new Redactor();

        $redacted = $redactor->redact([
            'Authorization' => 'Bearer eyJ.secret.jwt',
            'api-key' => 'sk_live_123',
            'Merchant Key' => 'mk_secret',
            'nested' => [
                'gateway_payload' => ['card' => '4242424242424242', 'crc' => 'abc'],
                'safe_count' => 3,
                'safe_flag' => true,
                'safe_null' => null,
                'cookie_jar' => 'session=xyz',
            ],
            'obj' => (object) [
                'signature' => 'sig-999',
                'note' => '<b>visible</b>',
            ],
        ]);

        self::assertSame('[redacted]', $redacted['Authorization']);
        self::assertSame('[redacted]', $redacted['api-key']);
        self::assertSame('[redacted]', $redacted['Merchant Key']);
        self::assertSame('[redacted]', $redacted['nested']['gateway_payload']);
        self::assertSame('[redacted]', $redacted['nested']['cookie_jar']);
        self::assertSame(3, $redacted['nested']['safe_count']);
        self::assertTrue($redacted['nested']['safe_flag']);
        self::assertNull($redacted['nested']['safe_null']);
        self::assertSame('[redacted]', $redacted['obj']['signature']);
        self::assertSame('visible', $redacted['obj']['note']);
    }

    public function testRedactsSecretsInsideUrlsInlineCredentialsAndStripsHtmlTags(): void
    {
        $redactor = new Redactor();

        $url = 'https://shop.test/?fluent-cart=custom_checkout&order_hash=abc123&token=secret999&safe=ok';
        $redactedUrl = $redactor->text($url);

        self::assertStringNotContainsString('abc123', $redactedUrl);
        self::assertStringNotContainsString('secret999', $redactedUrl);
        self::assertStringContainsString('fluent-cart=custom_checkout', $redactedUrl);
        self::assertStringContainsString('order_hash=[redacted]', $redactedUrl);
        self::assertStringContainsString('token=[redacted]', $redactedUrl);
        self::assertStringContainsString('&safe=ok', $redactedUrl);

        $inline = $redactor->text('<script>alert(1)</script>Gateway rejected api_key=sk_test_999, password: hunter2');
        self::assertStringNotContainsString('<script', $inline);
        self::assertStringNotContainsString('sk_test_999', $inline);
        self::assertStringNotContainsString('hunter2', $inline);
        self::assertStringContainsString('api_key=[redacted]', $inline);
        self::assertStringContainsString('password=[redacted]', $inline);
    }

    public function testEventRedactionNormalizesShapeAndStripsUnsafeMarkup(): void
    {
        $redactor = new Redactor();

        $event = $redactor->event([
            'id' => '42',
            'schedule_id' => '7',
            'event_type' => '<b>gateway_failed</b>',
            'message' => '<img src=x onerror=alert(1)>Declined with token=tok_live_abc',
            'context' => [
                'raw_ref' => ['secret' => '123'],
                'attempt' => 2,
            ],
        ]);

        self::assertSame(42, $event['id']);
        self::assertSame(7, $event['schedule_id']);
        self::assertSame('gateway_failed', $event['event_type']);
        self::assertStringNotContainsString('<img', $event['message']);
        self::assertStringNotContainsString('tok_live_abc', $event['message']);
        self::assertSame('[redacted]', $event['context']['raw_ref']);
        self::assertSame(2, $event['context']['attempt']);
    }
}
