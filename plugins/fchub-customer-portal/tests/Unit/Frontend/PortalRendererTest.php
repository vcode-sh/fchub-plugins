<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Frontend;

use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\FluentCart\{PortalApi, PortalGate, RestTransport, RestResult};
use FChubCustomerPortal\Frontend\PortalRenderer;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use FluentCart\App\Services\CustomerIdentity\{EmailVerificationService, EmailClaimPortal};
use PHPUnit\Framework\TestCase;

final class PortalRendererTest extends TestCase
{
    private RestTransport $transport;

    protected function setUp(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 9;
        $GLOBALS['fchub_cp_test_page_id'] = 42;
        \FluentCart\Api\StoreSettings::$pageId = 42;
        \FluentCart\App\Services\TemplateService::$profileUrl = 'https://example.test/account';
        $_SERVER['REQUEST_URI'] = '/account';
        $_GET = [];
        foreach (['enqueued_modules', 'interactivity_config', 'asset_events', 'enqueued_scripts', 'inline_scripts'] as $key) {
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
        CustomerResource::$linkCalls = [];
        CustomerResource::$customer = null;
        \FluentCart\App\Models\Subscription::$exists = false;
        CustomerProfileHandler::$customCalls = 0;
        CustomerProfileHandler::$customHtml = '';
        CustomerProfileHandler::$echoHtml = '';
        CustomerProfileHandler::$echoOnly = false;
        CustomerProfileHandler::$renderCalls = 0;
        CustomerProfileHandler::$appCalls = 0;
        EmailVerificationService::$required = [false];
        EmailVerificationService::$requiredCalls = 0;
        EmailVerificationService::$enabled = false;
        EmailClaimPortal::$html = '';
        $this->transport = new class implements RestTransport {
            public array $calls = [];
            public RestResult $result;
            public function __construct() { $this->result = new RestResult(500, ['message' => 'private diagnostic']); }
            public function get(string $route, array $query): RestResult { $this->calls[] = [$route, $query]; return $this->result; }
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_cp_test_user_id'], $GLOBALS['fchub_cp_test_page_id'], $GLOBALS['fchub_cp_test_filters'], $_SERVER['REQUEST_URI']);
        $_GET = [];
        \FluentCart\Api\StoreSettings::$pageId = 0;
        \FluentCart\App\Services\TemplateService::$profileUrl = '';
        EmailClaimPortal::$html = '';
        CustomerProfileHandler::$echoHtml = '';
        CustomerResource::$customer = null;
        \FluentCart\App\Models\Subscription::$exists = false;
        foreach (['enqueued_modules', 'interactivity_config', 'asset_events', 'enqueued_scripts', 'inline_scripts'] as $key) {
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
    }

    private function render(string $path = '', string $version = '2.3.1'): string
    {
        $_SERVER['REQUEST_URI'] = '/account/' . $path;
        return (new PortalRenderer(new PortalGate($version), new PortalApi($this->transport)))->render([], '<p>Saved home</p>', 'class="fcp-dashboard"');
    }

    public function testOffPageNeverAdmitsOrReadsData(): void
    {
        $GLOBALS['fchub_cp_test_page_id'] = 99;
        self::assertSame('', $this->render('profile'));
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
        self::assertSame([], CustomerResource::$linkCalls);
        self::assertSame([], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testAdmissionReturnsBeforeCustomerContextCustomAndTransport(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 0;
        self::assertStringContainsString('fct_auth_wrap', $this->render());
        self::assertSame([], CustomerResource::$linkCalls);
        $GLOBALS['fchub_cp_test_user_id'] = 9;
        EmailVerificationService::$required = [true];
        EmailClaimPortal::$html = '<p>Verify now</p>';
        self::assertStringContainsString('Verify now', $this->render());
        self::assertSame([], CustomerResource::$linkCalls);
        self::assertSame([], $this->transport->calls);
        self::assertSame(0, CustomerProfileHandler::$customCalls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testStockFallbackKeepsEntireBufferedDashboard(): void
    {
        CustomerProfileHandler::$echoHtml = '<p>stock mount</p>';
        self::assertSame('<p>stock mount</p>' . CustomerProfileHandler::$loginHtml, $this->render('', '2.4.0'));
        self::assertSame([], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testHomeUsesRenderedChildrenWithoutReadingApi(): void
    {
        $html = $this->render();
        self::assertSame(1, substr_count($html, '<p>Saved home</p>'));
        self::assertStringContainsString('data-wp-router-region="fchub-customer-portal"', $html);
        self::assertStringContainsString('data-wp-init="callbacks.ready"', $html);
        self::assertTrue($GLOBALS['fchub_cp_test_enqueued_modules']['fchub-cp-dashboard-view']);
        $config = $GLOBALS['fchub_cp_test_interactivity_config']['fchub/customer-portal'];
        self::assertSame('synthetic-rest-nonce', $config['nonce']);
        self::assertSame('https://example.test/account/', $config['baseUrl']);
        self::assertStringContainsString('/customer-profile/', $config['restRoot']);
        self::assertSame([], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testDeferredHomeRunsOnceWithTheAdmittedContextAndSameApi(): void
    {
        $api = new PortalApi($this->transport);
        $calls = 0;
        $content = static function (PortalContext $context, PortalApi $receivedApi) use (&$calls, $api): string {
            ++$calls;
            self::assertSame($api, $receivedApi);
            self::assertTrue($context->location->isProfilePage);
            self::assertNotEmpty(CustomerResource::$linkCalls);
            return '<p>Deferred home</p>';
        };
        $html = (new PortalRenderer(new PortalGate('2.3.1'), $api))->render([], $content, '');
        self::assertSame(1, $calls);
        self::assertSame(1, substr_count($html, '<p>Deferred home</p>'));
        self::assertSame([], $this->transport->calls);
    }

    public function testDeferredHomeNeverRunsBeforeAdmissionOrForAnotherDestination(): void
    {
        $executed = false;
        $content = static function () use (&$executed): string { $executed = true; return '<p>Private home</p>'; };
        $renderer = new PortalRenderer(new PortalGate('2.3.1'), new PortalApi($this->transport));
        $GLOBALS['fchub_cp_test_page_id'] = 99;
        $renderer->render([], $content, '');
        $GLOBALS['fchub_cp_test_page_id'] = 42;
        $GLOBALS['fchub_cp_test_user_id'] = 0;
        $renderer->render([], $content, '');
        $GLOBALS['fchub_cp_test_user_id'] = 9;
        EmailVerificationService::$required = [true];
        $renderer->render([], $content, '');
        EmailVerificationService::$required = [false];
        (new PortalRenderer(new PortalGate('2.4.0'), new PortalApi($this->transport)))->render([], $content, '');
        foreach (['purchase-history', 'order/one', 'missing', 'profile', 'subscription/one'] as $path) {
            $_SERVER['REQUEST_URI'] = '/account/' . $path;
            $renderer->render([], $content, '');
        }
        $_GET = ['fcp' => 'manage'];
        $_SERVER['REQUEST_URI'] = '/account/subscription/one';
        $renderer->render([], $content, '');
        $_GET = [];
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/custom_endpoints'][] = static fn () => ['extra' => []];
        $_SERVER['REQUEST_URI'] = '/account/extra';
        $renderer->render([], $content, '');
        self::assertFalse($executed);
    }

    public function testEmptyCustomContentResolvesOnceBeforeNavigation(): void
    {
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/custom_endpoints'][] = static fn () => ['extra' => []];
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/global_customer_menu_items'][] = static function ($items) {
            self::assertSame(1, CustomerProfileHandler::$customCalls);
            return $items;
        };
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/active_tab'][] = static fn () => 'downloads';
        $html = $this->render('extra');
        self::assertStringContainsString('fcp-layout', $html);
        self::assertStringContainsString('href="https://example.test/account/downloads" aria-current="page"', $html);
        self::assertSame(1, CustomerProfileHandler::$customCalls);
        self::assertStringNotContainsString('data-wp-', $html);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
        self::assertSame([], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testCustomEndpointOverrideKeepsNativeLookingPathAndCallbackOutputUntouched(): void
    {
        $_GET = ['fcp' => 'manage'];
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/custom_endpoints'][] = static fn () => ['subscription' => []];
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/active_tab'][] = static fn () => 'downloads';
        CustomerProfileHandler::$customHtml = '<form>Extension form</form><script>extension()</script>';
        $html = $this->render('subscription/one');
        self::assertSame(1, substr_count($html, CustomerProfileHandler::$customHtml));
        self::assertSame(1, CustomerProfileHandler::$customCalls);
        self::assertStringContainsString('href="https://example.test/account/downloads" aria-current="page"', $html);
        self::assertStringNotContainsString('data-wp-', $html);
        self::assertSame([], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testMissingOwnedDetailAndDataErrorsStayInsideFrameWithoutDiagnostics(): void
    {
        $this->transport->result = new RestResult(422, []);
        self::assertStringContainsString('fcp-layout', $this->render('order/missing'));
        self::assertStringContainsString('Not found', $this->render('order/missing'));
        $this->transport->result = new RestResult(500, ['message' => 'private diagnostic']);
        $html = $this->render('purchase-history');
        self::assertStringContainsString('Unable to load your account', $html);
        self::assertStringContainsString('fcp-layout', $html);
        self::assertStringNotContainsString('private diagnostic', $html);
    }

    public function testPrefixedQueryIsUnslashedAndPassedToTheOwningReader(): void
    {
        $_GET = ['fcp_page' => '3', 'fcp_search' => "O\\'Brien", 'page' => '99'];
        $this->render('purchase-history');
        self::assertSame([['orders', ['page' => 3, 'per_page' => 10, 'search' => "O'Brien"]]], $this->transport->calls);
    }

    public function testProgrammingErrorsAreNotDisguisedAsCustomerDataFailures(): void
    {
        $this->transport = new class implements RestTransport {
            public function get(string $route, array $query): RestResult { throw new \LogicException('broken invariant'); }
        };
        $this->expectException(\LogicException::class);
        $this->render('purchase-history');
    }

    public function testProfileSectionsEmbedOneNativeMountInsideTheExistingFrame(): void
    {
        $this->transport->result = new RestResult(200, ['sections' => [['html' => 'extension']]]);
        EmailClaimPortal::$html = '<p>Claim notice</p>';
        $html = $this->render('profile');
        self::assertStringContainsString('fcp-layout', $html);
        self::assertSame(1, substr_count($html, 'data-fluent-cart-customer-profile-app'));
        self::assertSame(1, substr_count($html, '<p>Claim notice</p>'));
        self::assertStringContainsString('href="https://example.test/account/profile" aria-current="page"', $html);
        self::assertStringNotContainsString('data-wp-', $html);
        self::assertSame(0, CustomerProfileHandler::$renderCalls);
        self::assertSame(2, EmailVerificationService::$requiredCalls, 'Only the original admission runs.');
        self::assertSame([['sections', ['filter' => 'profile_sections']]], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
    }

    public function testManagedSubscriptionRefreshesProfileFactsAndKeepsSubscriptionsActive(): void
    {
        $_GET = ['fcp' => 'manage'];
        CustomerResource::$customer = new \FluentCart\App\Models\Customer(7, 'Member', 'member@example.test', '');
        \FluentCart\App\Models\Subscription::$exists = true;
        $this->transport->result = new RestResult(200, ['sections' => [['html' => 'extension']]]);
        $html = $this->render('subscription/one');
        self::assertStringContainsString('fcp-layout', $html);
        self::assertSame(1, substr_count($html, 'data-fluent-cart-customer-profile-app'));
        self::assertStringContainsString('href="https://example.test/account/subscriptions" aria-current="page"', $html);
        self::assertStringNotContainsString('data-wp-', $html);
        self::assertSame(0, CustomerProfileHandler::$renderCalls);
        self::assertSame([['sections', ['filter' => 'profile_sections']]], $this->transport->calls);
        self::assertStringContainsString('"profileHasSections":true', $GLOBALS['fchub_cp_test_inline_scripts']['fchub-cp-fluentcart-bridge']['before'][0]);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_modules', $GLOBALS);
    }

    public function testOrdinarySubscriptionRemainsOwnedWithoutNativeAssetsOrSectionLookup(): void
    {
        $this->transport->result = new RestResult(404, []);
        $html = $this->render('subscription/one');
        self::assertStringContainsString('data-wp-router-region', $html);
        self::assertStringNotContainsString('data-fluent-cart-customer-profile-app', $html);
        self::assertSame([['subscriptions/one', []]], $this->transport->calls);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }
}
