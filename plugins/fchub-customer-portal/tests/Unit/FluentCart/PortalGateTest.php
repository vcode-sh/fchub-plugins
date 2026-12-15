<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\FluentCart;

use FChubCustomerPortal\FluentCart\AdmissionState;
use FChubCustomerPortal\FluentCart\PortalGate;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Hooks\Handlers\ShortCodes\CustomerProfileHandler;
use FluentCart\App\Services\CustomerIdentity\EmailClaimPortal;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PortalGateTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 0;
        EmailVerificationService::$enabled = false;
        EmailVerificationService::$required = [false];
        EmailVerificationService::$requiredCalls = 0;
        EmailClaimPortal::$html = '';
        EmailClaimPortal::$linkCallsAtRender = [];
        EmailClaimPortal::$requiredCallsAtRender = 0;
        CustomerResource::$linkCalls = [];
        CustomerResource::$customer = null;
        CustomerProfileHandler::$echoHtml = '';
        CustomerProfileHandler::$echoOnly = false;
        CustomerProfileHandler::$customHtml = '';
        CustomerProfileHandler::$customCalls = 0;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_cp_test_page_id'], $GLOBALS['fchub_cp_test_filters'], $_SERVER['REQUEST_URI']);
        \FluentCart\Api\StoreSettings::$pageId = 0;
        \FluentCart\App\Services\TemplateService::$profileUrl = '';
        \FluentCart\Api\ModuleSettings::$license = false;
        \FluentCart\App\App::$pro = false;
        \FluentCart\App\Services\ProductReviewService::$enabled = 'no';
        \FluentCart\App\Models\Subscription::$exists = false;
        CustomerResource::$customer = null;
        CustomerProfileHandler::$echoHtml = '';
        CustomerProfileHandler::$echoOnly = false;
    }

    public function testConfiguredLocationUsesSegmentBoundaryAndNoCustomerLookup(): void
    {
        \FluentCart\Api\StoreSettings::$pageId = 42;
        \FluentCart\App\Services\TemplateService::$profileUrl = 'https://example.test/site/account';
        $GLOBALS['fchub_cp_test_page_id'] = 42;
        $_SERVER['REQUEST_URI'] = '/site/account/orders?ignored=1';
        $gate = new PortalGate('2.3.1');
        self::assertTrue($gate->location()->isProfilePage);
        self::assertSame('orders', $gate->location()->relativePath);
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/global_customer_menu_items'][] = static function ($items, $args) {
            $items['support'] = ['label' => 'Support', 'link' => $args['base_url'] . 'support'];
            return $items;
        };
        self::assertSame('https://example.test/site/account/support', $gate->navigation([], $gate->location()->baseUrl)[0]->url);
        $_SERVER['REQUEST_URI'] = '/site/accounting';
        self::assertFalse($gate->location()->isProfilePage);
        self::assertSame([], CustomerResource::$linkCalls);
    }

    public function testContextSnapshotsActualVisibilityAndRegistryKeys(): void
    {
        CustomerResource::$customer = new \FluentCart\App\Models\Customer(7, 'Member', 'm@example.test', 'photo');
        \FluentCart\App\Models\Subscription::$exists = true;
        \FluentCart\Api\ModuleSettings::$license = true;
        \FluentCart\App\App::$pro = true;
        \FluentCart\App\Services\ProductReviewService::$enabled = 'yes';
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/custom_endpoints'][] = static fn () => ['extra' => ['page_id' => 9]];
        $gate = new PortalGate('2.3.1');
        $context = $gate->context($gate->location());
        self::assertSame('Member', $context->customer->name);
        self::assertTrue($context->customer->hasSubscriptions);
        self::assertSame(['customer_id', 7], \FluentCart\App\Models\Subscription::$where);
        self::assertTrue($context->routing->licensesEnabled);
        self::assertTrue($context->routing->reviewsEnabled);
        self::assertFalse($context->routing->profileHasSections);
        self::assertSame(['extra'], $context->routing->customEndpoints);
    }

    public function testContextFallsBackToWordPressWithoutInventingSubscriptions(): void
    {
        $GLOBALS['fchub_cp_test_current_user'] = (object) ['ID' => 8, 'display_name' => 'WP Member', 'user_email' => 'wp@example.test'];
        try {
            $gate = new PortalGate('2.3.1');
            $context = $gate->context($gate->location());
            self::assertSame('WP Member', $context->customer->name);
            self::assertSame('wp@example.test', $context->customer->email);
            self::assertSame('https://example.test/avatar/8', $context->customer->avatarUrl);
            self::assertFalse($context->customer->hasSubscriptions);
            self::assertFalse($context->routing->licensesEnabled);
        } finally {
            unset($GLOBALS['fchub_cp_test_current_user']);
        }
    }

    public function testStockEchoAndReturnAreCombinedAndBufferDepthRestored(): void
    {
        CustomerProfileHandler::$echoHtml = '<div>dashboard</div>';
        $level = ob_get_level();
        self::assertSame('<div>dashboard</div>' . CustomerProfileHandler::$loginHtml, (new PortalGate('2.3.1'))->stockDashboard());
        self::assertSame($level, ob_get_level());
        CustomerProfileHandler::$echoOnly = true;
        self::assertSame('<div>dashboard</div>', (new PortalGate('2.3.1'))->stockDashboard());
    }

    public function testEmptyCustomContentStillCallsResolverOnceAndReadsActiveTab(): void
    {
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/customer_portal/active_tab'][] = static function () {
            self::assertSame(1, CustomerProfileHandler::$customCalls);
            return 'extra';
        };
        $content = (new PortalGate('2.3.1'))->customContent();
        self::assertSame('', $content->html);
        self::assertSame('extra', $content->activeTab);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function versions(): iterable
    {
        yield 'floor' => ['2.3.1', true];
        yield 'patch above floor' => ['2.3.9', true];
        yield 'below floor' => ['2.3.0', false];
        yield 'next minor' => ['2.4.0', false];
        yield 'next minor beta' => ['2.4.0-beta1', false];
        yield 'next minor dev' => ['2.4.0-dev', false];
        yield 'next minor RC' => ['2.4.0-RC1', false];
        yield 'not active' => ['', false];
    }

    #[DataProvider('versions')]
    public function testVersionRange(string $version, bool $compatible): void
    {
        $failure = (new PortalGate($version))->incompatibility();

        $compatible ? self::assertNull($failure) : self::assertIsString($failure);
    }

    public function testStockDashboardKeepsReturnedLoginMarkup(): void
    {
        self::assertSame(CustomerProfileHandler::$loginHtml, (new PortalGate('2.3.1'))->stockDashboard());
    }

    public function testOffPageLocationDoesNotReadCustomer(): void
    {
        $location = (new PortalGate('2.3.1'))->location();
        self::assertFalse($location->isProfilePage);
        self::assertSame('', $location->baseUrl);
        self::assertSame([], CustomerResource::$linkCalls);
    }

    public function testIncompatibilityNamesTheVersion(): void
    {
        self::assertSame(
            'FluentCart 2.4.0 is outside the tested range >= 2.3.1, < 2.4.0.',
            (new PortalGate('2.4.0'))->incompatibility(),
        );
    }

    public function testMissingSymbolsListsMissingClassesAndMethods(): void
    {
        $missing = PortalGate::missingSymbols([
            CustomerProfileHandler::class => ['render', 'renamedMethod'],
            'FluentCart\\Gone\\Klass' => ['anything'],
        ]);

        self::assertSame([
            CustomerProfileHandler::class . '::renamedMethod',
            'FluentCart\\Gone\\Klass',
        ], $missing);
    }

    public function testRealRequirementsAreSatisfiedByTheStubbedApi(): void
    {
        self::assertSame([], PortalGate::missingSymbols(PortalGate::REQUIRED));
    }

    public function testLoggedOutGetsFluentCartsLoginAndNothingIsLinked(): void
    {
        $admission = (new PortalGate('2.3.1'))->admit();

        self::assertSame(AdmissionState::LoggedOut, $admission->state);
        self::assertSame(CustomerProfileHandler::$loginHtml, $admission->html);
        self::assertSame([], CustomerResource::$linkCalls);
    }

    public function testAdmittedLinksTheCustomerFirstAndCarriesTheClaimNotice(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 5;
        EmailClaimPortal::$html = '<div>claim</div>';

        $admission = (new PortalGate('2.3.1'))->admit();

        self::assertSame(AdmissionState::Admitted, $admission->state);
        self::assertSame('<div>claim</div>', $admission->html);
        self::assertSame([true], EmailClaimPortal::$linkCallsAtRender);
        self::assertSame([true], CustomerResource::$linkCalls, 'Without verification, a missing customer is created.');
    }

    public function testVerificationEnabledLinksWithoutCreating(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 5;
        EmailVerificationService::$enabled = true;

        (new PortalGate('2.3.1'))->admit();

        self::assertSame([false], CustomerResource::$linkCalls);
    }

    public function testVerificationRequiredSkipsLinkingAndBlocks(): void
    {
        $GLOBALS['fchub_cp_test_user_id'] = 5;
        EmailVerificationService::$required = [true];
        EmailClaimPortal::$html = '<div>verify</div>';

        $admission = (new PortalGate('2.3.1'))->admit();

        self::assertSame(AdmissionState::VerificationPending, $admission->state);
        self::assertSame('<div>verify</div>', $admission->html);
        self::assertSame([], CustomerResource::$linkCalls);
    }

    public function testRequirementIsReCheckedAfterTheClaimNoticeRenders(): void
    {
        // FluentCart re-checks after EmailClaimPortal::render(); a claim can start verification.
        $GLOBALS['fchub_cp_test_user_id'] = 5;
        EmailVerificationService::$required = [false, true];

        self::assertSame(AdmissionState::VerificationPending, (new PortalGate('2.3.1'))->admit()->state);
        self::assertSame(1, EmailClaimPortal::$requiredCallsAtRender);
        self::assertSame(2, EmailVerificationService::$requiredCalls);
    }
}
