<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Frontend;

use FChubCustomerPortal\Domain\{PortalContext, PortalLocation, RouteContext};
use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Frontend\Interactivity;
use FChubCustomerPortal\Views\ActionForm;
use PHPUnit\Framework\TestCase;

final class InteractivityTest extends TestCase
{
    public function testMenuLinksRequireOwnedRouteAndExactOriginAndBaseSegment(): void
    {
        $context = new PortalContext(new PortalLocation(42, 'https://example.test/account', '', '', true),
            new CustomerIdentity('', '', '', false), new RouteContext(true, true, true, ['custom']));
        foreach (['https://example.test/account/orders', 'https://evil.test/account/order/1',
            'https://example.test/accounting/order/1', 'https://example.test/account/custom',
            'https://example.test/account/profile', 'https://example.test/account/reviews',
            'https://example.test/account/subscription/1?fcp=manage'] as $url) {
            self::assertSame('', Interactivity::navigationLink($url, $context), $url);
        }
        self::assertSame(Interactivity::ownedLink(), Interactivity::navigationLink('https://example.test/account/order/1', $context));
        self::assertSame(Interactivity::ownedLink(), Interactivity::navigationLink('https://EXAMPLE.test:443/account/order/1', $context));
    }

    public function testFormContextIsScopedEscapedAndCannotOverrideRuntimeState(): void
    {
        $html = ActionForm::attributes('address-delete', ['id' => '"><script>', 'confirmation' => 'Delete this?', 'ready' => false, 'busy' => true]);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('actions.submit', $html);
        self::assertStringContainsString('data-wp-key=', $html);
        self::assertStringNotContainsString('&quot;ready&quot;', $html);
        self::assertStringContainsString('"busy":false', $html);
        self::assertStringContainsString('context.mustReload', ActionForm::status());
        self::assertStringNotContainsString('actions.navigate', ActionForm::status());
    }
}
