<?php

declare(strict_types=1);

namespace FChubPortalExtender\Tests\Unit\Storage;

use FChubPortalExtender\Storage\EndpointRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EndpointRepositoryTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['fchub_pe_options'] = [];
        $GLOBALS['fchub_pe_option_updates'] = [];
    }

    #[Test]
    public function testSanitizeIconValueStripsScriptTagsFromSvg(): void
    {
        $repo = new EndpointRepository();
        $dirty = '<svg viewBox="0 0 24 24"><script>alert(1)</script><path d="M0 0h24v24H0z"/></svg>';

        $clean = $repo->sanitizeIconValue('svg', $dirty);

        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('alert(1)', $clean);
        self::assertStringContainsString('<svg viewBox="0 0 24 24">', $clean);
        self::assertStringContainsString('<path d="M0 0h24v24H0z" />', $clean);
    }

    #[Test]
    public function testSanitizeIconValueStripsAnimateAndEventHandlersFromSvg(): void
    {
        $repo = new EndpointRepository();
        $dirty = '<svg onload="alert(1)" viewBox="0 0 24 24">'
            . '<animate onbegin="alert(2)" attributeName="x" dur="1s" />'
            . '<set attributeName="onmouseover" to="alert(3)" />'
            . '<foreignObject><iframe src="https://evil.test"></iframe></foreignObject>'
            . '<circle cx="12" cy="12" r="6" onclick="alert(4)" />'
            . '</svg>';

        $clean = $repo->sanitizeIconValue('svg', $dirty);

        self::assertStringNotContainsString('<animate', $clean);
        self::assertStringNotContainsString('<set', $clean);
        self::assertStringNotContainsString('foreignObject', $clean);
        self::assertStringNotContainsString('<iframe', $clean);
        self::assertStringNotContainsString('onload', $clean);
        self::assertStringNotContainsString('onbegin', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringContainsString('<circle cx="12" cy="12" r="6" />', $clean);
    }

    #[Test]
    public function testSanitizeIconValuePreventsDashiconQuoteBreakout(): void
    {
        $repo = new EndpointRepository();
        $dirty = 'dashicons-star-filled" onmouseover="alert(1)';

        $clean = $repo->sanitizeIconValue('dashicon', $dirty);

        self::assertStringNotContainsString('"', $clean);
        self::assertStringNotContainsString(' ', $clean);
        self::assertSame('dashicons-star-filledonmouseoveralert1', $clean);
        self::assertSame('dashicons-admin-home', $repo->sanitizeIconValue('dashicon', 'dashicons-admin-home'));
    }

    #[Test]
    public function testSanitizeIconValueRejectsJavascriptUrls(): void
    {
        $repo = new EndpointRepository();

        self::assertSame('', $repo->sanitizeIconValue('url', 'javascript:alert(1)'));
        self::assertSame('https://example.com/icon.png', $repo->sanitizeIconValue('url', 'https://example.com/icon.png'));
    }

    #[Test]
    public function testSanitizeIconValueStripsSpanStyleAndWhitespaceOrUnclosedDangerousTags(): void
    {
        $repo = new EndpointRepository();

        // <span style="..."> is NOT permitted in raw SVG icons
        $spanAttack = '<svg viewBox="0 0 24 24"><span style="position:fixed;inset:0">spoof</span><path d="M0 0"/></svg>';
        $cleanSpan = $repo->sanitizeIconValue('svg', $spanAttack);
        self::assertStringNotContainsString('<span', $cleanSpan);
        self::assertStringNotContainsString('position:fixed', $cleanSpan);
        self::assertStringContainsString('<path d="M0 0" />', $cleanSpan);

        // <style> tag and body are stripped
        $styleAttack = '<svg viewBox="0 0 24 24"><style>body{display:none}</style><circle cx="12" cy="12" r="4"/></svg>';
        $cleanStyle = $repo->sanitizeIconValue('svg', $styleAttack);
        self::assertStringNotContainsString('<style', $cleanStyle);
        self::assertStringNotContainsString('display:none', $cleanStyle);
        self::assertStringContainsString('<circle cx="12" cy="12" r="4" />', $cleanStyle);

        // Closing tags with whitespace before '>' and mixed case are stripped
        $wsCloseAttack = '<svg viewBox="0 0 24 24"><ScRiPt>alert(1)</sCrIpT ><path d="M1 1"/></svg>';
        $cleanWs = $repo->sanitizeIconValue('svg', $wsCloseAttack);
        self::assertStringNotContainsString('alert(1)', $cleanWs);
        self::assertStringNotContainsString('ScRiPt', $cleanWs);
        self::assertStringContainsString('<path d="M1 1" />', $cleanWs);

        // Unclosed dangerous tags strip their trailing payload
        $unclosedAttack = '<svg viewBox="0 0 24 24"><path d="M2 2"/><script>alert(99)';
        $cleanUnclosed = $repo->sanitizeIconValue('svg', $unclosedAttack);
        self::assertStringNotContainsString('<script', $cleanUnclosed);
        self::assertStringNotContainsString('alert(99)', $cleanUnclosed);
        self::assertStringContainsString('<path d="M2 2" />', $cleanUnclosed);
    }

    #[Test]
    public function testSanitizeIconValueCoercesNonStringsSafely(): void
    {
        $repo = new EndpointRepository();

        self::assertSame('', $repo->sanitizeIconValue('svg', null));
        self::assertSame('', $repo->sanitizeIconValue('svg', ['nested' => '<script>alert(1)</script>']));
        self::assertSame('', $repo->sanitizeIconValue('dashicon', ['evil']));
        self::assertSame('', $repo->sanitizeIconValue('url', new \stdClass()));
        self::assertSame('123', $repo->sanitizeIconValue('dashicon', 123));
    }

    #[Test]
    public function testUpdateResanitizesStoredIconValueWhenIconTypeChanges(): void
    {
        $repo = new EndpointRepository();

        $created = $repo->create([
            'slug'       => 'custom-tab',
            'title'      => 'Custom Tab',
            'type'       => 'shortcode',
            'shortcode'  => '[tab]',
            'icon_type'  => 'svg',
            'icon_value' => '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>',
        ]);

        // Switching icon_type without passing icon_value re-sanitizes the existing value
        $asDashicon = $repo->update($created['id'], ['icon_type' => 'dashicon']);
        self::assertNotNull($asDashicon);
        self::assertSame('dashicon', $asDashicon['icon_type']);
        self::assertStringNotContainsString('<', $asDashicon['icon_value']);
        self::assertStringNotContainsString('"', $asDashicon['icon_value']);
        self::assertStringNotContainsString(' ', $asDashicon['icon_value']);

        $asUrl = $repo->update($created['id'], [
            'icon_type'  => 'svg',
            'icon_value' => '<svg viewBox="0 0 24 24"><path d="M0 0"/></svg>',
        ]);
        $switchedToUrl = $repo->update($asUrl['id'], ['icon_type' => 'url']);
        self::assertNotNull($switchedToUrl);
        self::assertSame('url', $switchedToUrl['icon_type']);
        self::assertStringNotContainsString('<', $switchedToUrl['icon_value']);
        self::assertStringNotContainsString('>', $switchedToUrl['icon_value']);
        self::assertStringNotContainsString('"', $switchedToUrl['icon_value']);
    }

    #[Test]
    public function testSavePersistsEndpointsOptionWithAutoloadEnabled(): void
    {
        $repo = new EndpointRepository();

        $created = $repo->create([
            'slug'       => 'support-desk',
            'title'      => 'Support Desk',
            'type'       => 'shortcode',
            'shortcode'  => '[support_desk]',
            'icon_type'  => 'dashicon',
            'icon_value' => 'dashicons-sos" onclick="alert(1)',
        ]);

        self::assertCount(1, $GLOBALS['fchub_pe_option_updates']);
        self::assertSame('fchub_portal_endpoints', $GLOBALS['fchub_pe_option_updates'][0]['option']);
        self::assertTrue($GLOBALS['fchub_pe_option_updates'][0]['autoload']);
        self::assertStringNotContainsString('"', $created['icon_value']);
    }
}
