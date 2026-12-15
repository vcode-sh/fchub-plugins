<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Bootstrap;

defined('ABSPATH') || exit;

/** Registers modules after plugin loading; adapters own dependency checks. */
final class Plugin
{
    public static function boot(): void
    {
        add_action('plugins_loaded', self::registerModules(...), 20);
    }

    private static function registerModules(): void
    {
        foreach (ModuleRegistry::classes() as $moduleClass) {
            (new $moduleClass())->register();
        }
    }
}
