<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap;

use FChubRedsys\Gateway\RedsysGatewayRegistrar;
use FChubRedsys\Support\AdminNotice;

final class Plugin
{
    private static ?ContainerContract $container = null;

    public static function boot(): void
    {
        if (self::$container !== null) {
            return;
        }

        $container = new Container();
        $container->set(Services::ADMIN_NOTICE, static fn (): AdminNotice => new AdminNotice());
        $container->set(Services::GATEWAY_REGISTRAR, static fn (): RedsysGatewayRegistrar => new RedsysGatewayRegistrar());

        self::$container = $container;

        foreach (ModuleRegistry::classes() as $moduleClass) {
            if (!is_string($moduleClass) || !class_exists($moduleClass) || !is_subclass_of($moduleClass, ModuleContract::class)) {
                continue;
            }

            $module = is_subclass_of($moduleClass, ContainerAwareModule::class)
                ? new $moduleClass($container)
                : new $moduleClass();

            $module->register();
        }
    }

    public static function container(): ?ContainerContract
    {
        return self::$container;
    }
}
