<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap;

use FChubPaymentPlans\Bootstrap\Modules\DatabaseModule;
use FChubPaymentPlans\Storage\Migrations;

final class Plugin
{
    private static ?ServiceContainer $container = null;

    /** @var list<class-string<ModuleContract>> */
    private const CRITICAL_MODULES = [
        DatabaseModule::class,
    ];

    /** @var list<string> */
    private static array $bootErrors = [];

    public static function boot(): void
    {
        if (self::$container !== null) {
            return;
        }

        self::$container = new ServiceContainer();

        $modules = array_map(
            static fn (string $class): ModuleContract => new $class(),
            ModuleRegistry::classes(),
        );

        foreach ($modules as $module) {
            self::runModulePhase($module, 'services');
        }

        foreach ($modules as $module) {
            self::runModulePhase($module, 'register');
        }

        if (self::$bootErrors !== []) {
            add_action('admin_notices', [self::class, 'renderBootErrors']);
        }
    }

    public static function container(): ServiceContainer
    {
        if (self::$container === null) {
            throw new \RuntimeException('Plugin container has not been initialised.');
        }

        return self::$container;
    }

    public static function activate(): void
    {
        // The plugin has not booted yet: "plugins_loaded" has passed by the time WordPress activates it.
        $container = new ServiceContainer();
        Services::register($container);
        $container->get(Migrations::class)->migrate();
    }

    public static function reset(): void
    {
        self::$container = null;
        self::$bootErrors = [];
    }

    public static function isAdminRequest(): bool
    {
        return is_admin() && ! self::isRestRequest();
    }

    public static function isRestRequest(): bool
    {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }

        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])
            ? sanitize_url(wp_unslash($_SERVER['REQUEST_URI'])) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            : '';

        return str_contains($uri, '/wp-json/');
    }

    public static function renderBootErrors(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }

        foreach (self::$bootErrors as $message) {
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        }
    }

    private static function runModulePhase(ModuleContract $module, string $phase): void
    {
        $moduleClass = $module::class;
        if (! self::shouldLoadModule($moduleClass)) {
            return;
        }

        try {
            $module->{$phase}(self::container());
        } catch (\Throwable $throwable) {
            self::bootFailure($moduleClass, $phase, $throwable);
        }
    }

    private static function shouldLoadModule(string $moduleClass): bool
    {
        return match ($moduleClass) {
            \FChubPaymentPlans\Bootstrap\Modules\AdminModule::class => self::isAdminRequest(),
            \FChubPaymentPlans\Bootstrap\Modules\FluentCartMenuModule::class => self::isAdminRequest() || self::isRestRequest(),
            default => true,
        };
    }

    private static function bootFailure(string $moduleClass, string $phase, \Throwable $throwable): void
    {
        $message = sprintf(
            'FCHub Payment Plans could not load %s during %s: %s',
            $moduleClass,
            $phase,
            $throwable->getMessage(),
        );

        self::$bootErrors[] = $message;
        error_log($message);

        if (in_array($moduleClass, self::CRITICAL_MODULES, true)) {
            throw $throwable;
        }
    }
}
