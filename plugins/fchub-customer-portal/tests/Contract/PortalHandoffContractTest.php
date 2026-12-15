<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FChubCustomerPortal\Tests\Surface\RenderSession;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Services\CustomerIdentity\EmailVerificationService;
use FluentCart\App\Services\TemplateService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/surface/RenderSession.php';

/** Real enqueue/render proof; browser execution belongs to the separate handoff lane. */
final class PortalHandoffContractTest extends TestCase
{
    private const BRIDGE = 'fchub-cp-fluentcart-bridge';
    private const NATIVE = 'fluentcart-customer-js';

    // Native loaders have function statics: a new process, never a reset, owns this bootstrap.
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testManagedNativeEmbeddingPrintsItsRealBootstrapAndRestoresState(): void
    {
        global $wpdb;
        $guard = new MutationGuard();
        $saved = $this->isolateRegistries();
        $fixture = null;
        $session = null;
        $userId = get_current_user_id();
        try {
            $fixture = new ContractFixture(managedTransaction: true);
            $session = new RenderSession();
            $pageSlug = trim(str_replace(home_url('/'), '', TemplateService::getCustomerProfileUrl()), '/');
            self::assertSame($pageSlug, (new StoreSettings())->getCustomerDashboardPageSlug(),
                'Stop before native localisation: configured dashboard slug differs from the actual page URL.');
            // Native read services construct the encrypter; never let that create an owner option.
            add_filter('pre_option_fluent-cart_enc_key', static fn (): string => base64_encode('handoff-test-key'));
            wp_set_current_user($fixture->userId);
            CustomerResource::resetCurrentCustomerRuntimeCache();
            self::assertFalse(wp_script_is(self::NATIVE, 'enqueued'), 'This process must own the first native bootstrap.');
            $this->assertExcludedDocuments($session, $fixture);

            $sectionsRead = 0;
            add_filter('fluent_cart/customer_portal/profile_sections', static function () use (&$sectionsRead): array {
                ++$sectionsRead;
                return ['contract-handoff' => ['component' => '<p>Contract profile section</p>']];
            });
            $assetActions = 0;
            add_action('fluent_cart/customer_dashboard/enqueue_assets', static function () use (&$assetActions): void {
                ++$assetActions;
                wp_register_style('contract-handoff-addon', false);
                wp_enqueue_style('contract-handoff-addon');
            });
            $session->route('subscription/' . $fixture->subscriptionUuid, ['fcp' => 'manage']);
            $_SERVER['REQUEST_URI'] .= '?fcp=manage';
            $html = $session->render();
            $this->assertNativeFrame($html, $fixture);
            self::assertSame(1, $sectionsRead, 'A non-profile native embed must read real profile sections once.');
            self::assertSame(1, $assetActions, 'The public native asset action must still execute.');
            self::assertTrue(wp_style_is('contract-handoff-addon', 'enqueued'));
            $this->assertBootstrap($session, $fixture);
            self::assertSame([], $guard->blocked, 'No mail, HTTP, scheduler, queue or settings write may escape.');
        } finally {
            try {
                $session?->restore();
            } finally {
                try {
                    $fixture?->cleanup();
                } finally {
                    try {
                        $guard->restore();
                    } finally {
                        $this->restoreRegistries($saved);
                    }
                }
            }
        }
        self::assertSame($userId, get_current_user_id());
        self::assertSame([], $guard->blocked);
        self::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        self::assertSame(0, (new Subscription())->getConnection()->transactionLevel());
        self::assertNull(Subscription::query()->where('uuid', $fixture->subscriptionUuid)->first());
        foreach ($saved as $key => [$exists, $value]) {
            self::assertSame($exists, array_key_exists($key, $GLOBALS), $key);
            if ($exists) {
                self::assertSame($value, $GLOBALS[$key], $key . ' must regain its original process state.');
            }
        }
    }

    private function assertExcludedDocuments(RenderSession $session, ContractFixture $fixture): void
    {
        global $wpdb;
        $modules = clone wp_script_modules();
        $session->route();
        self::assertStringContainsString('data-wp-router-region=', $session->render());
        $this->assertNativeAssetsAbsent();
        $session->route('', [], false);
        self::assertSame('', $session->render());
        $this->assertNativeAssetsAbsent();
        $session->route();
        wp_set_current_user(0);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        self::assertStringContainsString('fct_auth_wrap', $session->render());
        $this->assertNativeAssetsAbsent();
        wp_set_current_user($fixture->userId);
        CustomerResource::resetCurrentCustomerRuntimeCache();
        $fixture->markEmailUnverified();
        self::assertTrue(EmailVerificationService::isRequired($fixture->userId));
        self::assertStringNotContainsString('data-fluent-cart-customer-profile-app', $session->render());
        $this->assertNativeAssetsAbsent();
        $wpdb->delete($wpdb->usermeta, ['user_id' => $fixture->userId, 'meta_key' => EmailVerificationService::UNVERIFIED_META_KEY]);
        wp_cache_delete($fixture->userId, 'user_meta');
        CustomerResource::resetCurrentCustomerRuntimeCache();
        add_filter('fluent_cart/customer_portal/custom_endpoints', static fn (): array => [
            'contract-handoff' => ['render_callback' => static function (): void {
                echo '<p id="contract-custom-handoff">Contract custom output</p>';
            }],
        ]);
        $session->route('contract-handoff');
        $custom = $session->render();
        self::assertSame(1, substr_count($custom, 'id="contract-custom-handoff"'));
        self::assertStringNotContainsString('data-fluent-cart-customer-profile-app', $custom);
        self::assertStringNotContainsString('data-wp-router-region=', $custom);
        $this->assertNativeAssetsAbsent();
        // Earlier owned-document checks must not lend their module queue to the native specimen.
        $GLOBALS['wp_script_modules'] = $modules;
    }

    private function assertNativeAssetsAbsent(): void
    {
        self::assertFalse(wp_script_is(self::BRIDGE, 'enqueued'));
        self::assertFalse(wp_script_is(self::NATIVE, 'enqueued'));
        self::assertFalse(wp_style_is('fluentcart-customer-css', 'enqueued'));
    }

    private function assertNativeFrame(string $html, ContractFixture $fixture): void
    {
        foreach (['fcp-header', 'fcp-navigation', $fixture->customerName,
            'fcp-fluentcart fluent-cart-customer-profile-app'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
        self::assertSame(1, substr_count($html, 'data-fluent-cart-customer-profile-app'));
        self::assertSame(1, substr_count($html, '<app/>'));
        self::assertStringNotContainsString('fct-customer-navs', $html);
        self::assertStringNotContainsString('data-wp-router-region=', $html);
        self::assertStringNotContainsString('data-wp-on--click="actions.navigate"', $html);
        self::assertStringNotContainsString('Loading…', $html);
        self::assertNotContains('fchub-cp-dashboard-view', wp_script_modules()->get_queue());
    }

    private function assertBootstrap(RenderSession $session, ContractFixture $fixture): void
    {
        $scripts = wp_scripts();
        self::assertSame(['wp-hooks'], $scripts->registered[self::BRIDGE]->deps);
        self::assertSame(['wp-i18n', 'wp-hooks'], $scripts->registered[self::NATIVE]->deps);
        self::assertSame(1, $scripts->get_data(self::BRIDGE, 'group'));
        self::assertSame(1, $scripts->get_data(self::NATIVE, 'group'));
        self::assertFalse((bool) $scripts->get_data(self::BRIDGE, 'strategy'));
        $before = implode("\n", $scripts->get_data(self::BRIDGE, 'before'));
        self::assertSame(1, preg_match('/window\.fchubCustomerPortalBridge\s*=\s*(\{[^\n]+\})\s*;?/', $before, $match));
        $config = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($session->baseUrl, $config['baseUrl']);
        self::assertTrue($config['profileHasSections']);
        self::assertContains('contract-handoff', $config['customEndpoints']);
        self::assertIsBool($config['licensesEnabled']);
        $data = (string) $scripts->get_data(self::NATIVE, 'data');
        self::assertSame(1, preg_match('/var fluentcart_customer_profile_vars = (\{[^\n]+\});/', $data, $match));
        $native = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(rtrim($session->baseUrl, '/'), rtrim($native['app_url'], '/'));
        self::assertSame(trim((string) wp_parse_url($session->baseUrl, PHP_URL_PATH), '/'), $native['app_slug']);
        self::assertSame(get_userdata($fixture->userId)->user_email, $native['customer_email']);
        foreach (['shop', 'currency_signs', 'currency_decimals', 'rest', 'datei18', 'el_strings', 'wp_locale'] as $key) {
            self::assertNotEmpty($native[$key], 'Native localisation must supply ' . $key);
        }
        $level = ob_get_level();
        ob_start();
        try {
            $scripts->do_head_items();
            $head = (string) ob_get_contents();
            ob_clean();
            $scripts->do_footer_items();
            $footer = (string) ob_get_contents();
            ob_clean();
            wp_print_styles(['fluent-cart-customer-profile-global', 'fluentcart-customer-css']);
            $styles = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        foreach ([self::BRIDGE, self::NATIVE] as $handle) {
            self::assertStringNotContainsString('id="' . $handle . '-js"', $head);
        }
        $printed = $head . $footer;
        $hooks = $this->scriptTag($printed, 'wp-hooks');
        $i18n = $this->scriptTag($printed, 'wp-i18n');
        $bridge = $this->scriptTag($printed, self::BRIDGE);
        $nativeTag = $this->scriptTag($printed, self::NATIVE);
        self::assertLessThan(strpos($printed, $bridge), strpos($printed, $hooks));
        self::assertLessThan(strpos($printed, $nativeTag), strpos($printed, $bridge));
        self::assertLessThan(strpos($printed, $nativeTag), strpos($printed, $i18n));
        self::assertLessThan(strpos($printed, $bridge), strpos($printed, 'window.fchubCustomerPortalBridge'));
        self::assertLessThan(strpos($printed, $nativeTag), strpos($printed, 'var fluentcart_customer_profile_vars'));
        self::assertStringContainsString('type="module"', $nativeTag);
        foreach (['type="module"', ' async', ' defer'] as $attribute) {
            self::assertStringNotContainsString($attribute, $bridge);
        }
        self::assertStringNotContainsString(' async', $nativeTag);
        foreach (['fluent-cart-customer-profile-global-css', 'fluentcart-customer-css-css'] as $id) {
            self::assertMatchesRegularExpression('/\bid=[\'\"]' . preg_quote($id, '/') . '[\'\"]/', $styles);
        }
        self::assertStringContainsString('customer-profile-global.css', $styles);
        self::assertStringContainsString('customer-profile.css', $styles);
    }

    private function scriptTag(string $html, string $handle): string
    {
        self::assertSame(1, preg_match_all('/<script\b[^>]*\bid="' . preg_quote($handle, '/') . '-js"[^>]*>/', $html, $matches), $handle);
        return $matches[0][0];
    }

    private function isolateRegistries(): array
    {
        $saved = [];
        foreach (['wp_scripts', 'wp_styles', 'wp_script_modules', 'wp_interactivity',
            'concatenate_scripts', 'compress_scripts', 'compress_css'] as $key) {
            $saved[$key] = [array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null];
            if (is_object($GLOBALS[$key] ?? null)) {
                $GLOBALS[$key] = clone $GLOBALS[$key];
                if ($key === 'wp_scripts' || $key === 'wp_styles') {
                    $GLOBALS[$key]->registered = array_map(static fn ($dependency) => clone $dependency, $GLOBALS[$key]->registered);
                }
            }
        }
        return $saved;
    }

    private function restoreRegistries(array $saved): void
    {
        foreach ($saved as $key => [$exists, $value]) {
            if ($exists) {
                $GLOBALS[$key] = $value;
            } else {
                unset($GLOBALS[$key]);
            }
        }
    }
}
