<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\Plugin;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Support\AdminMenu;
use FChubPaymentPlans\Support\FluentCartProductRouteAssets;

final class FluentCartMenuModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        $menu = $container->get(AdminMenu::class);
        if (! $menu instanceof AdminMenu) {
            throw new \RuntimeException('Admin menu service is not registered.');
        }

        add_filter('fluent_cart/product_admin_items', [$menu, 'addProductMenuItem'], 10, 2);
        add_filter('fluent_cart/global_admin_menu_items', [$menu, 'addGlobalMenuItem'], 10, 2);

        if (! Plugin::isAdminRequest()) {
            return;
        }

        $assets = $container->get(FluentCartProductRouteAssets::class);
        if (! $assets instanceof FluentCartProductRouteAssets) {
            throw new \RuntimeException('FluentCart product route assets are not registered.');
        }

        add_action('fluent_cart/loading_app', [$assets, 'enqueue']);
    }
}
