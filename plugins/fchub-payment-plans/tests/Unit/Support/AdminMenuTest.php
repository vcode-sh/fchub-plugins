<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use FChubPaymentPlans\Bootstrap\Modules\AdminModule;
use FChubPaymentPlans\Support\AdminAssets;
use FChubPaymentPlans\Support\AdminMenu;
use FChubPaymentPlans\Support\AdminPageRenderer;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class AdminMenuTest extends PluginTestCase
{
    public function testProductMenuItemEnforcesCapabilityRequiresPositiveProductIdAndSupportsObjectContext(): void
    {
        $menu = new AdminMenu();

        $fromArray = $menu->addProductMenuItem([], [
            'product_id' => 123,
            'base_url' => 'https://example.com/wp-admin/admin.php?page=fluent-cart#/',
        ]);
        self::assertSame(
            'https://example.com/wp-admin/admin.php?page=fluent-cart#/products/123/payment-plan',
            $fromArray['fchub_payment_plans']['link'],
        );

        $fromObject = $menu->addProductMenuItem([], (object) [
            'product_id' => 456,
            'base_url' => 'https://example.com/wp-admin/admin.php?page=fluent-cart#',
        ]);
        self::assertSame(
            'https://example.com/wp-admin/admin.php?page=fluent-cart#/products/456/payment-plan',
            $fromObject['fchub_payment_plans']['link'],
        );

        // Missing or zero product_id must not inject a broken route.
        self::assertSame([], $menu->addProductMenuItem([], []));
        self::assertSame([], $menu->addProductMenuItem([], ['product_id' => 0]));

        // Unauthorized users must not receive the menu item.
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;
        self::assertSame([], $menu->addProductMenuItem([], ['product_id' => 123]));
    }

    public function testGlobalMenuItemSwitchesBetweenNativeSpaAndStandaloneFallbackAndDeduplicatesKey(): void
    {
        $nativeMenu = new AdminMenu(true);
        $nativeItems = $nativeMenu->addGlobalMenuItem([
            'fchub_payment_plans' => ['label' => 'Stale', 'link' => '#'],
        ]);
        self::assertCount(1, $nativeItems);
        self::assertSame(
            'https://example.com/wp-admin/admin.php?page=fluent-cart#/payment-plans',
            $nativeItems['fchub_payment_plans']['link'],
        );

        $fallbackMenu = new AdminMenu(false);
        $fallbackItems = $fallbackMenu->addGlobalMenuItem([]);
        self::assertSame('admin.php?page=' . Constants::PLUGIN_SLUG, $fallbackItems['fchub_payment_plans']['link']);

        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;
        self::assertSame([], $fallbackMenu->addGlobalMenuItem([]));
    }

    public function testAdminModuleRedirectGuardsRespectCapabilityStandaloneFlagAndProductId(): void
    {
        self::assertTrue(AdminModule::shouldRedirectToFluentCartSpa(true));
        self::assertFalse(AdminModule::shouldRedirectToFluentCartSpa(false));
        self::assertSame(
            'https://example.com/wp-admin/admin.php?page=fluent-cart#/payment-plans',
            AdminModule::fluentCartSpaRedirectUrl(),
        );

        $_GET['product_id'] = '42';
        self::assertSame(
            'https://example.com/wp-admin/admin.php?page=fluent-cart#/products/42/payment-plan',
            AdminModule::fluentCartSpaRedirectUrl(),
        );

        $_GET['standalone'] = '1';
        self::assertFalse(AdminModule::shouldRedirectToFluentCartSpa(true));

        unset($_GET['standalone'], $_GET['product_id']);
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;
        self::assertFalse(AdminModule::shouldRedirectToFluentCartSpa(true));
    }

    public function testAdminPageRendererBlocksUnauthorizedUsers(): void
    {
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = false;

        $this->expectException(\RuntimeException::class);
        (new AdminPageRenderer())->render();
    }

    public function testAdminAssetsCollectsImportedCssDeduplicatedWithoutInfiniteLoopOnCycles(): void
    {
        $assets = new AdminAssets();
        $manifest = [
            'entry' => [
                'file' => 'assets/main.js',
                'css' => ['assets/main.css'],
                'imports' => ['chunkA'],
            ],
            'chunkA' => [
                'file' => 'assets/a.js',
                'css' => ['assets/shared.css'],
                'imports' => ['chunkB'],
            ],
            'chunkB' => [
                'file' => 'assets/b.js',
                'css' => ['assets/shared.css', 'assets/b.css'],
                'imports' => ['chunkA', 'missingChunk'],
            ],
        ];

        $css = $assets->cssFilesForEntry($manifest['entry'], $manifest);

        self::assertSame(['assets/main.css', 'assets/shared.css', 'assets/b.css'], $css);
    }
}
