<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Blocks;

use FChubCustomerPortal\Blocks\DashboardBlock;
use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\{PortalContext, PortalLocation, RouteContext};
use FChubCustomerPortal\FluentCart\PortalApi;
use FChubCustomerPortal\Frontend\WidgetContext;
use FChubCustomerPortal\Tests\Support\FakeTransport;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use PHPUnit\Framework\TestCase;

final class DashboardBlockTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['filters', 'global_styles', 'wrapper_attributes', 'enqueued_modules', 'enqueued_scripts', 'interactivity_config'] as $key) {
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
    }

    public function testTrustedPreviewUsesOnlySuppliedIdentityAndNeverTraversesHomeOrBootstrapsClients(): void
    {
        $transport = new FakeTransport([]);
        $portal = new PortalContext(new PortalLocation(0, 'https://example.test/sample-account', '', 'order/private', false),
            new CustomerIdentity('Fictional Member', 'fictional@example.test', '', true), new RouteContext(true, true, false, []));
        $block = new \WP_Block(['innerContent' => [null]], [WidgetContext::KEY => new WidgetContext($portal, new PortalApi($transport), true)]);
        $block->inner_blocks = [new class extends \WP_Block {
            public function render($options = []): string { throw new \LogicException('Preview must not render saved children.'); }
        }];
        CustomerResource::$linkCalls = [];
        CustomerProfileHandler::$renderCalls = 0;
        CustomerProfileHandler::$appCalls = 0;
        EmailVerificationService::$requiredCalls = 0;
        $html = DashboardBlock::render([], '<p>Already rendered content</p>', $block);
        self::assertStringContainsString('Fictional Member', $html);
        self::assertStringContainsString('fictional@example.test', $html);
        self::assertStringContainsString('Edit your Home content below', $html);
        self::assertStringContainsString('inert', $html);
        self::assertStringNotContainsString('Already rendered content', $html);
        self::assertSame([], CustomerResource::$linkCalls);
        self::assertSame([], $transport->calls);
        self::assertSame(0, EmailVerificationService::$requiredCalls);
        self::assertSame(0, CustomerProfileHandler::$renderCalls);
        self::assertSame(0, CustomerProfileHandler::$appCalls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
        self::assertArrayNotHasKey('fchub_cp_test_interactivity_config', $GLOBALS);
    }
}
