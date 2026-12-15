<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\FluentCart;

use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\{PortalContext, PortalLocation, RouteContext};
use FChubCustomerPortal\FluentCart\EmbeddedPortal;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use PHPUnit\Framework\TestCase;

final class EmbeddedPortalTest extends TestCase
{
    protected function setUp(): void
    {
        CustomerProfileHandler::$renderCalls = 0;
        CustomerProfileHandler::$appCalls = 0;
        CustomerProfileHandler::$renderApp = null;
        foreach (['actions', 'asset_events', 'enqueued_scripts', 'inline_scripts', 'enqueued_modules'] as $key) {
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
    }

    protected function tearDown(): void
    {
        CustomerProfileHandler::$renderApp = null;
        foreach (['actions', 'asset_events', 'enqueued_scripts', 'inline_scripts'] as $key) {
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
    }

    private function context(): PortalContext
    {
        return new PortalContext(
            new PortalLocation(42, 'https://example.test/site/account/', '', 'subscription/one', true),
            new CustomerIdentity('Member', 'member@example.test', '', true),
            new RouteContext(true, true, true, ['support', '</script>\'"&']),
        );
    }

    public function testNativeMountUsesScopedWrapperAndKeepsAddonLoaderAfterClassicBridge(): void
    {
        $addonCalls = 0;
        add_action('fluent_cart/customer_dashboard/enqueue_assets', static function () use (&$addonCalls): void { $addonCalls++; });
        $level = ob_get_level();
        $html = (new EmbeddedPortal())->render($this->context());
        self::assertSame($level, ob_get_level());
        self::assertSame('<div class="fcp-fluentcart fluent-cart-customer-profile-app fct-customer-dashboard-app-container"><div class="fct-customer-dashboard-main-content">'
            . '<div data-fluent-cart-customer-profile-app><app/></div></div></div>', $html);
        self::assertSame(1, CustomerProfileHandler::$appCalls);
        self::assertSame(0, CustomerProfileHandler::$renderCalls);
        self::assertSame(1, $addonCalls);
        self::assertSame([
            'inline:fchub-cp-fluentcart-bridge:before', 'enqueue:fchub-cp-fluentcart-bridge',
            'native-global', 'native-app', 'enqueue:fluentcart-customer-js',
        ], $GLOBALS['fchub_cp_test_asset_events']);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
        $script = $GLOBALS['fchub_cp_test_inline_scripts']['fchub-cp-fluentcart-bridge']['before'][0];
        self::assertStringNotContainsString('</script>', $script);
        self::assertStringContainsString('\\u003C', $script);
        self::assertStringContainsString('\\u0026', $script);
        self::assertStringContainsString('\\u0027', $script);
        self::assertStringContainsString('\\u0022', $script);
        self::assertSame([
            'baseUrl' => 'https://example.test/site/account/', 'licensesEnabled' => true,
            'profileHasSections' => true, 'customEndpoints' => ['support', '</script>\'"&'],
        ], json_decode(substr($script, strlen('window.fchubCustomerPortalBridge = '), -1), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testNativeMountFailureRestoresEveryBufferItOpened(): void
    {
        CustomerProfileHandler::$renderApp = static function (): void {
            echo 'partial';
            ob_start();
            echo 'nested';
            throw new \LogicException('native render failed');
        };
        $level = ob_get_level();
        try {
            (new EmbeddedPortal())->render($this->context());
            self::fail('The native error must propagate.');
        } catch (\LogicException $error) {
            self::assertSame('native render failed', $error->getMessage());
        } finally {
            self::assertSame($level, ob_get_level());
        }
    }
}
