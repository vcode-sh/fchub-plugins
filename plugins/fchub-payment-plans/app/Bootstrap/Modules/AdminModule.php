<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Support\AdminAssets;
use FChubPaymentPlans\Support\AdminPageRenderer;
use FChubPaymentPlans\Support\Constants;

final class AdminModule implements ModuleContract
{
    private const MODULE_IMPORT_MAP_CLASS = '\\FluentCart\\App\\Hooks\\Handlers\\ModuleImportMap';

    #[\Override]
    public function services(ServiceContainer $container): void
    {
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        add_action('admin_menu', static function () use ($container): void {
            $renderer = $container->get(AdminPageRenderer::class);
            if (! $renderer instanceof AdminPageRenderer) {
                throw new \RuntimeException('Admin page renderer is not registered.');
            }

            add_menu_page(
                __('Payment Plans', Constants::TEXT_DOMAIN),
                __('Payment Plans', Constants::TEXT_DOMAIN),
                'manage_options',
                Constants::PLUGIN_SLUG,
                static function () use ($renderer): void {
                    $renderer->render();
                },
                'dashicons-money-alt',
                58,
            );
        });

        add_action('load-toplevel_page_' . Constants::PLUGIN_SLUG, static function (): void {
            self::maybeRedirectToFluentCartSpa();
        });

        add_action('admin_enqueue_scripts', static function (string $hookSuffix = '') use ($container): void {
            if (! self::isPluginPage($hookSuffix)) {
                return;
            }

            $assets = $container->get(AdminAssets::class);
            if (! $assets instanceof AdminAssets) {
                throw new \RuntimeException('Admin assets helper is not registered.');
            }

            $assets->enqueue();
        });
    }

    public static function shouldRedirectToFluentCartSpa(?bool $nativeSpaAvailable = null): bool
    {
        if (! current_user_can('manage_options')) {
            return false;
        }

        if (isset($_GET['standalone'])) {
            return false;
        }

        return $nativeSpaAvailable ?? class_exists(self::MODULE_IMPORT_MAP_CLASS);
    }

    public static function fluentCartSpaRedirectUrl(): string
    {
        $productId = isset($_GET['product_id']) ? absint(wp_unslash($_GET['product_id'])) : 0;
        if ($productId > 0) {
            return admin_url(sprintf('admin.php?page=fluent-cart#/products/%d/payment-plan', $productId));
        }

        return admin_url('admin.php?page=fluent-cart#/payment-plans');
    }

    private static function maybeRedirectToFluentCartSpa(string $redirectCallback = 'wp_safe_redirect'): void
    {
        if (! self::shouldRedirectToFluentCartSpa() || ! is_callable($redirectCallback)) {
            return;
        }

        $redirectCallback(self::fluentCartSpaRedirectUrl());
        exit;
    }

    private static function isPluginPage(string $hookSuffix): bool
    {
        if ($hookSuffix === 'toplevel_page_' . Constants::PLUGIN_SLUG) {
            return true;
        }

        $page = isset($_GET['page']) ? sanitize_key((string) wp_unslash($_GET['page'])) : '';

        return $page === Constants::PLUGIN_SLUG;
    }
}
