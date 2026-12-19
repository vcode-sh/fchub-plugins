<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Modules;

use FChubCustomerPortal\Blocks\DashboardBlock;
use FChubCustomerPortal\Bootstrap\ModuleRegistry;
use FChubCustomerPortal\Frontend\WidgetContext;
use FChubCustomerPortal\Modules\{AssetsModule, BlocksModule, EditorApiModule, PortalModule, WidgetsModule};
use PHPUnit\Framework\TestCase;

final class PortalModulesTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['actions', 'filters', 'scripts', 'blocks', 'capabilities', 'global_styles', 'wrapper_attributes', 'screen', 'transients'] as $key) {
            unset($GLOBALS['fchub_cp_test_' . $key]);
        }
    }

    public function testModulesRegisterOnlyTheirLifecycleHooks(): void
    {
        self::assertSame([BlocksModule::class, PortalModule::class, AssetsModule::class, WidgetsModule::class, EditorApiModule::class], ModuleRegistry::classes());
        (new BlocksModule())->register();
        (new PortalModule())->register();
        (new AssetsModule())->register();
        (new WidgetsModule())->register();
        (new EditorApiModule())->register();
        self::assertSame(['init', 'admin_notices', 'rest_api_init'], array_keys($GLOBALS['fchub_cp_test_actions']));
        self::assertArrayNotHasKey('fchub_cp_test_scripts', $GLOBALS);
        self::assertArrayNotHasKey('fchub_cp_test_blocks', $GLOBALS);
        self::assertCount(3, $GLOBALS['fchub_cp_test_actions']['init']);
    }

    public function testBridgeRegistersAsClassicFooterScriptWithoutEnqueueing(): void
    {
        if (!defined('FCHUB_CP_URL')) {
            define('FCHUB_CP_URL', 'https://example.test/plugin/');
            define('FCHUB_CP_VERSION', '0.1.0');
        }
        (new AssetsModule())->registerAssets();
        self::assertSame([
            'src' => FCHUB_CP_URL . 'blocks/dashboard/fluentcart-bridge.js',
            'deps' => ['wp-hooks'], 'version' => FCHUB_CP_VERSION, 'in_footer' => true,
        ], $GLOBALS['fchub_cp_test_scripts']['fchub-cp-fluentcart-bridge']);
        self::assertArrayNotHasKey('fchub_cp_test_enqueued_scripts', $GLOBALS);
    }

    public function testRegistrationUsesNativeMetadataAndOneCallback(): void
    {
        if (!defined('FCHUB_CP_URL')) {
            define('FCHUB_CP_URL', 'https://example.test/plugin/');
            define('FCHUB_CP_VERSION', '0.1.0');
        }
        (new BlocksModule())->registerBlock();
        self::assertCount(2, $GLOBALS['fchub_cp_test_scripts']);
        self::assertCount(1, $GLOBALS['fchub_cp_test_blocks']);
        self::assertSame(['wp-blocks', 'wp-block-editor', 'wp-element', 'wp-data', 'wp-i18n', 'fchub-cp-sections-editor', 'wp-components', 'wp-api-fetch', 'wp-a11y'],
            $GLOBALS['fchub_cp_test_scripts']['fchub-cp-dashboard-editor']['deps']);
        self::assertSame([DashboardBlock::class, 'render'], $GLOBALS['fchub_cp_test_blocks'][FCHUB_CP_PATH . 'blocks/dashboard']['render_callback']);
        self::assertTrue($GLOBALS['fchub_cp_test_blocks'][FCHUB_CP_PATH . 'blocks/dashboard']['skip_inner_blocks']);
        self::assertSame([WidgetContext::KEY], $GLOBALS['fchub_cp_test_blocks'][FCHUB_CP_PATH . 'blocks/dashboard']['uses_context']);
        $metadata = json_decode(file_get_contents(FCHUB_CP_PATH . 'blocks/dashboard/block.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(3, $metadata['apiVersion']);
        self::assertSame('file:./style.css', $metadata['style']);
        self::assertArrayNotHasKey('viewScriptModule', $metadata);
        self::assertFalse($metadata['supports']['multiple']);
        self::assertSame(['interactive' => true, 'clientNavigation' => true], $metadata['supports']['interactivity']);
        self::assertSame(['@wordpress/interactivity', '@wordpress/interactivity-router'],
            $GLOBALS['fchub_cp_test_script_modules']['fchub-cp-dashboard-view']['deps']);
        self::assertSame(['navigation', 'density', 'sections'], array_keys($metadata['attributes']));
        self::assertSame([WidgetContext::KEY], $metadata['usesContext']);
    }

    public function testNativeWrapperReceivesResolvedTokensFromTheWholeStyleTree(): void
    {
        $GLOBALS['fchub_cp_test_global_styles'] = ['color' => ['text' => '#123456']];
        self::assertSame('', DashboardBlock::render([], '<p>Home</p>', new \WP_Block()));
        self::assertSame('fcp-dashboard', $GLOBALS['fchub_cp_test_wrapper_attributes']['class']);
        self::assertStringContainsString('#123456', $GLOBALS['fchub_cp_test_wrapper_attributes']['style']);
    }

    public function testCompatibilityDiagnosticIsAdministratorOnlyAndEscaped(): void
    {
        $module = new PortalModule();
        ob_start();
        $module->compatibilityNotice();
        self::assertSame('', ob_get_clean());
        $GLOBALS['fchub_cp_test_capabilities']['manage_options'] = true;
        $GLOBALS['fchub_cp_test_screen'] = (object) ['id' => 'edit-post'];
        ob_start();
        $module->compatibilityNotice();
        self::assertSame('', ob_get_clean());
        self::assertArrayNotHasKey('fchub_cp_test_transients', $GLOBALS);

        $GLOBALS['fchub_cp_test_screen'] = (object) ['id' => 'plugins'];
        ob_start();
        $module->compatibilityNotice();
        $html = ob_get_clean();
        self::assertStringContainsString('notice-warning is-dismissible', $html);
        self::assertStringContainsString('FluentCart is not active.', $html);
        self::assertCount(1, $GLOBALS['fchub_cp_test_transients']);

        // Cache hit serves stored diagnostic reason without recomputing
        $cacheKey = array_key_first($GLOBALS['fchub_cp_test_transients']);
        $GLOBALS['fchub_cp_test_transients'][$cacheKey] = 'Cached incompatibility reason.';
        ob_start();
        $module->compatibilityNotice();
        $cachedHtml = ob_get_clean();
        self::assertStringContainsString('Cached incompatibility reason.', $cachedHtml);
        self::assertStringNotContainsString('FluentCart is not active.', $cachedHtml);

        // Empty cached string represents compatible state and outputs nothing
        $GLOBALS['fchub_cp_test_transients'][$cacheKey] = '';
        ob_start();
        $module->compatibilityNotice();
        self::assertSame('', ob_get_clean());
    }
}
