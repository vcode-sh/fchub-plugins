<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap;

use FChubRedsys\Support\Hooks;

final class ModuleRegistry
{
    /**
     * @return list<class-string<ModuleContract>>
     */
    public static function classes(): array
    {
        $modules = [
            Modules\InfrastructureModule::class,
            Modules\FluentCartRuntimeModule::class,
        ];

        /** @var list<class-string<ModuleContract>> */
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Hook constant resolves to the plugin-prefixed module registry filter.
        return apply_filters(Hooks::MODULES, $modules);
    }
}
