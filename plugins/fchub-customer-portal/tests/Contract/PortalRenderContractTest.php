<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FChubCustomerPortal\FluentCart\PortalGate;
use FChubCustomerPortal\Frontend\PortalRenderer;
use FChubCustomerPortal\Tests\Surface\RenderSession;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;

require_once dirname(__DIR__) . '/surface/RenderSession.php';
require_once dirname(__DIR__) . '/surface/TemporaryLicensing.php';

final class PortalRenderContractTest extends ContractTestCase
{
    private RenderSession $session;
    private array $reads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->session = new RenderSession();
        $this->session->route();
        add_filter('rest_pre_dispatch', function ($response, $server, $request) {
            $this->reads[] = $request->get_route();
            return $response;
        }, 10, 3);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->session)) {
                $this->session->restore();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function testHomeKeepsSavedChildrenAndNativeSupports(): void
    {
        $html = $this->session->render(['anchor' => 'account-test', 'className' => 'native-contract',
            'align' => 'wide', 'style' => ['color' => ['text' => '#123456', 'background' => '#fafafa'],
                'spacing' => ['padding' => ['top' => '23px']],
                'elements' => ['button' => ['color' => ['text' => '#ffffff', 'background' => '#224466']]]]],
            '<!-- wp:paragraph --><p>Saved Home child</p><!-- /wp:paragraph -->'
            . '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.invalid/">Native action</a></div><!-- /wp:button --></div><!-- /wp:buttons -->');
        foreach (['Saved Home child', 'Native action', 'native-contract', 'alignwide', 'account-test',
            '#123456', '#fafafa', 'padding-top:23px', 'wp-elements-'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        self::assertSame([], $this->reads);
        self::assertStringContainsString('#224466', wp_style_engine_get_stylesheet_from_context('block-supports'));
    }

    public function testRealReadViewsAndHiddenNavigationRemainRoutable(): void
    {
        foreach (['purchase-history' => 'CONTRACT-1', 'order/' . $this->fixture->orderUuid => 'Contract Download',
            'subscriptions' => 'Contract Download', 'subscription/' . $this->fixture->subscriptionUuid => '0042',
            'downloads' => 'Contract file', 'profile' => '1 Contract Street'] as $route => $text) {
            $this->session->route($route);
            $html = $this->session->render(['sections' => [['key' => 'purchase-history', 'visible' => false]]]);
            self::assertStringContainsString($text, $html, $route);
            self::assertDoesNotMatchRegularExpression('/<a[^>]+class="fcp-nav-link[^>]+href="[^"]*purchase-history"/', $html);
            self::assertStringNotContainsString('Something went wrong', $html, $route);
        }
        $this->session->route('purchase-history', ['fcp_search' => 'no-matching-contract-order']);
        self::assertStringContainsString('No orders found.', $this->session->render());
        self::assertNotEmpty($this->reads);
    }

    public function testBlockedAdmissionDoesNotReadPortalApi(): void
    {
        $this->session->route('purchase-history', [], false);
        self::assertSame('', $this->session->render());
        $this->session->route('purchase-history');
        wp_set_current_user(0);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        self::assertStringContainsString('fct_auth_wrap', $this->session->render());
        wp_set_current_user($this->fixture->userId);
        $this->fixture->markEmailUnverified();
        self::assertTrue(EmailVerificationService::isRequired($this->fixture->userId));
        self::assertStringNotContainsString('CONTRACT-1', $this->session->render());
        self::assertSame([], $this->reads);
    }

    public function testIncompatibleGateReturnsCompleteStockDashboard(): void
    {
        $gate = new PortalGate('2.4.0');
        $html = (new PortalRenderer($gate, $this->api))->render([], '', 'class="unused"');
        self::assertStringContainsString('data-fluent-cart-customer-profile-app', $html);
        self::assertStringNotContainsString('fcp-dashboard', $html);
        self::assertSame([], $this->reads);
    }

    public function testCustomCallbackAndActiveTabArePreservedWithSanitisedMenu(): void
    {
        add_filter('fluent_cart/customer_portal/custom_endpoints', static fn () => [
            'contract-extension' => ['render_callback' => static function (): void {
                echo '<form id="real-extension"><button>Extension action</button></form>';
            }],
        ]);
        add_filter('fluent_cart/global_customer_menu_items', static function (array $items): array {
            $items['contract-extension'] = ['label' => '<img src=x onerror=alert(1)>', 'link' => 'javascript:alert(1)',
                'icon_svg' => '<svg><script>alert(1)</script><path d="M0 0" /></svg>'];
            return $items;
        });
        $this->session->route('contract-extension');
        $html = $this->session->render();
        self::assertStringContainsString('<form id="real-extension">', $html);
        self::assertStringContainsString('aria-current="page"', $html);
        self::assertStringContainsString('&lt;img', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('href="javascript:', $html);
        self::assertSame([], $this->reads);
    }

    public function testHostileStoredIdentityAndProductRemainTextWhileRealSlotsKeepHtml(): void
    {
        $this->fixture->cleanup();
        $this->fixture = new ContractFixture(true);
        wp_set_current_user($this->fixture->userId);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        add_filter('fluent_cart/customer/order_details_section_parts', static function (array $parts): array {
            $parts['before_summary'] = '<aside id="real-slot">Extension summary</aside>';
            $parts['contract_extra'] = '<div id="extra-slot">Extra extension</div>';
            return $parts;
        });
        $this->session->route('order/' . $this->fixture->orderUuid);
        $html = $this->session->render();
        self::assertStringContainsString(esc_html($this->fixture->productTitle), $html);
        self::assertStringContainsString(esc_html($this->fixture->customerName), $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<svg onload=', $html);
        self::assertStringContainsString('<aside id="real-slot">', $html);
        self::assertStringContainsString('<div id="extra-slot">', $html);
        self::assertStringContainsString('fcp-status--positive', $html);
        self::assertStringContainsString('12.00', $html);
    }

    public function testRealProLicenseControllerHydratesTemporaryOwnedLicenses(): void
    {
        $this->fixture->cleanup();
        $temporary = new \FChubCustomerPortal\Tests\Surface\TemporaryLicensing();
        try {
            $this->fixture = new ContractFixture(false, true);
            wp_set_current_user($this->fixture->userId);
            CustomerResource::resetCurrentCustomerRuntimeCache();
            $this->session->route('licenses');
            $page = $this->api->licenses(1);
            self::assertCount(2, $page->items);
            $html = $this->session->render();
            self::assertStringContainsString('Contract Download', $html);
            self::assertStringContainsString($this->fixture->licenseKey, $html);
            self::assertStringContainsString('2 / 3', $html);
        } finally {
            try {
                $this->fixture->cleanup();
            } finally {
                $temporary->cleanup();
            }
        }
    }

    public function testActiveLicenseCapabilityHydratesRealRows(): void
    {
        $context = PortalGate::fromRuntime()->context(PortalGate::fromRuntime()->location());
        $this->session->route('licenses');
        $html = $this->session->render();
        if (!$context->routing->licensesEnabled) {
            self::assertSame([], $this->reads);
            self::assertStringContainsString('not found', strtolower($html));
            return;
        }
        self::assertNotSame('', $this->fixture->licenseKey);
        $licenses = $this->api->licenses(1);
        self::assertCount(2, $licenses->items);
        self::assertStringContainsString('Contract Download', $html);
        self::assertStringContainsString($this->fixture->licenseKey, $html);
    }
    public function testLicensingCleanupRestoresResourcesBeforeReportingAnAssertionFailure(): void
    {
        global $wpdb;
        $server = $GLOBALS['wp_rest_server'];
        $temporary = new \FChubCustomerPortal\Tests\Surface\TemporaryLicensing();
        $option = \FluentCart\Api\ModuleSettings::MODULE_SETTINGS_OPTION;
        $probe = static fn () => ['contract_cleanup_probe' => ['active' => 'no']];
        add_filter('pre_option_' . $option, $probe);
        try {
            $failed = false;
            try {
                $temporary->cleanup();
            } catch (\PHPUnit\Framework\AssertionFailedError) {
                $failed = true;
            }
            self::assertTrue($failed, 'The controlled cache mismatch must remain a failing assertion.');
            self::assertTrue($GLOBALS['wp_rest_server'] === $server, 'Cleanup must restore the REST server before reporting failure.');
            $suppressed = $wpdb->suppress_errors(true);
            try {
                foreach (['fct_licenses', 'fct_license_activations'] as $table) {
                    self::assertNull($wpdb->get_row('SHOW CREATE TABLE `' . $wpdb->prefix . $table . '`'));
                }
            } finally {
                $wpdb->suppress_errors($suppressed);
            }
        } finally {
            remove_filter('pre_option_' . $option, $probe);
            \FluentCart\Api\ModuleSettings::getAllSettings(false);
            $temporary->cleanup();
        }
    }

    public function testSnapshotFailureCannotPreventFixtureRollback(): void
    {
        global $wpdb;
        $property = new \ReflectionProperty(RenderSession::class, 'ownerSnapshot');
        $snapshot = $property->getValue($this->session);
        $property->setValue($this->session, 'controlled snapshot mismatch');
        try {
            try {
                $this->tearDown();
                self::fail('The controlled snapshot mismatch must remain an error.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('Owner page', $error->getMessage());
            }
            self::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
            self::assertSame('0', (string) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->users} WHERE ID = %d", $this->fixture->userId
            )));
        } finally {
            $property->setValue($this->session, $snapshot);
            $this->fixture->cleanup();
        }
    }

}
