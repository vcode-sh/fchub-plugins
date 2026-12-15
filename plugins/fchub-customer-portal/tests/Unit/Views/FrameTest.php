<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Views;

use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\{PortalContext, PortalLocation, PortalRoute, RouteContext};
use FChubCustomerPortal\Navigation\NavItem;
use FChubCustomerPortal\Views\Frame;
use PHPUnit\Framework\TestCase;

final class FrameTest extends TestCase
{
    public function testEscapingActiveNavigationAndTrustedBoundaries(): void
    {
        $routing = new RouteContext(false, false, false, []);
        $context = new PortalContext(new PortalLocation(1, 'https://example.test/account', '', 'order/one', true),
            new CustomerIdentity('<script>name</script>', 'a"@test', 'javascript:bad()', false), $routing);
        $html = Frame::render($context, PortalRoute::resolve('order/one', [], $routing), [
            new NavItem('purchase-history', '<Orders>', 'javascript:bad()', '<svg onload="bad()"><path d="M0 0" /></svg><script>bad()</script>'),
        ], '<form><button>Trusted body</button></form><script>custom()</script>', '<p>Adapter notice</p>', 'class="fcp-dashboard"', []);
        self::assertStringContainsString('&lt;script&gt;name&lt;/script&gt;', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringContainsString('a&quot;@test', $html);
        self::assertStringContainsString('&lt;Orders&gt;', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('onload', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringContainsString('<form><button>Trusted body</button></form><script>custom()</script>', $html);
        self::assertStringContainsString('action=logout', $html);
        self::assertStringNotContainsString('<main', $html);
    }

    public function testCustomRouteAndSafeIconUrlArePreservedWithPresentationSettings(): void
    {
        $routing = new RouteContext(false, false, false, ['help']);
        $context = new PortalContext(new PortalLocation(1, 'https://example.test/account', '', 'help', true),
            new CustomerIdentity('Member', 'member@example.test', 'https://example.test/avatar.png', false), $routing);
        $html = Frame::render($context, PortalRoute::resolve('help', [], $routing), [
            new NavItem('help', 'Help', 'https://example.test/account/help', '', 'https://example.test/help.svg', 'custom" onclick="bad'),
        ], '<p>Help</p>', '', 'class="fcp-dashboard"', ['navigation' => 'tabs', 'density' => 'compact']);
        self::assertStringContainsString('data-navigation="tabs" data-density="compact"', $html);
        self::assertStringContainsString('src="https://example.test/help.svg"', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringNotContainsString(' onclick="bad', $html);
        self::assertStringContainsString('src="https://example.test/avatar.png"', $html);
    }

    public function testNoticeDoesNotRenderCustomerOrNavigation(): void
    {
        self::assertSame('<section class="fcp-dashboard"><div class="fcp-message"><form>Verify</form></div></section>',
            Frame::notice('<form>Verify</form>', 'class="fcp-dashboard"'));
    }

    public function testEmbeddedViewKeepsPlainNavigationAndGroupsSubscriptionDetail(): void
    {
        $routing = new RouteContext(false, false, false, []);
        $context = new PortalContext(new PortalLocation(1, 'https://example.test/account/', '', 'subscription/one', true),
            new CustomerIdentity('Member', 'member@example.test', '', true), $routing);
        $html = Frame::render($context, PortalRoute::resolve('subscription/one', ['fcp' => 'manage'], $routing), [
            new NavItem('subscriptions', 'Subscriptions', 'https://example.test/account/subscriptions'),
            new NavItem('dashboard', 'Dashboard', 'https://example.test/account/'),
        ], '<form>Native controls</form>', '', 'class="fcp-dashboard"', []);
        self::assertStringContainsString('href="https://example.test/account/subscriptions" aria-current="page"', $html);
        self::assertStringNotContainsString('data-wp-', $html);
        self::assertStringContainsString('<form>Native controls</form>', $html);
    }
}
