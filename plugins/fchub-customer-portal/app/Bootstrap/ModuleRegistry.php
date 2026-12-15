<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Bootstrap;

defined('ABSPATH') || exit;

/** The ordered list of modules the plugin boots. Later plans append to it. */
final class ModuleRegistry
{
    /** @return list<class-string<ModuleContract>> */
    public static function classes(): array
    {
        return [
            \FChubCustomerPortal\Modules\BlocksModule::class,
            \FChubCustomerPortal\Modules\PortalModule::class,
            \FChubCustomerPortal\Modules\AssetsModule::class,
            \FChubCustomerPortal\Modules\WidgetsModule::class,
            \FChubCustomerPortal\Modules\EditorApiModule::class,
        ];
    }
}
