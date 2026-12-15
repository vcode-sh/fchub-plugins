<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Surface;

use FluentCart\Api\ModuleSettings;
use FluentCart\App\App;
use FluentCart\Framework\Http\Router;
use FluentCartPro\App\Modules\Licensing\Http\Controllers\CustomerProfileController;
use PHPUnit\Framework\Assert;

/** Supplies absent Pro tables only on this connection, without activating or migrating the module. */
final class TemporaryLicensing
{
    private array $tables = [];
    private mixed $server;
    private mixed $settingsFilter;
    private bool $active = true;
    private array $originalCache;
    private mixed $originalSettings;

    public function __construct()
    {
        global $wpdb;
        $this->server = $GLOBALS['wp_rest_server'] ?? null;
        $this->originalCache = ModuleSettings::getAllSettings(false);
        $this->originalSettings = $originalSettings = get_option(ModuleSettings::MODULE_SETTINGS_OPTION, []);
        $this->settingsFilter = static function () use ($originalSettings): array {
            $settings = $originalSettings;
            $settings['license']['active'] = 'yes';
            return $settings;
        };
        register_shutdown_function($this->cleanup(...));
        try {
            // Keep route changes inside the same failure cleanup boundary as the temporary tables.
            $GLOBALS['wp_rest_server'] = null;
            rest_get_server();
            foreach (['LicensesMigrator', 'LicenseActivationsMigrator'] as $migration) {
                $class = 'FluentCartPro\\App\\Modules\\Licensing\\Database\\Migrations\\' . $migration;
                $reflection = new \ReflectionClass($class);
                $source = file_get_contents($reflection->getFileName());
                Assert::assertSame(1, preg_match('/CREATE TABLE \$table \((.*?)\) \$charsetCollate;/s', $source, $match));
                $table = $wpdb->prefix . $class::$tableName;
                Assert::assertNull($wpdb->get_var($wpdb->prepare(
                    'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table
                )), 'Temporary fixture must never shadow a durable licensing table.');
                $body = preg_replace('/INDEX .*?(?:,|$)/m', '', $match[1]);
                $body = preg_replace('/,\s*$/', '', trim($body));
                $transaction = (string) $wpdb->get_var('SELECT @@in_transaction');
                Assert::assertNotFalse($wpdb->query('CREATE TEMPORARY TABLE `' . $table . '` (' . $body . ') ENGINE=InnoDB ' . $wpdb->get_charset_collate()));
                $this->tables[] = $table;
                $definition = $wpdb->get_row('SHOW CREATE TABLE `' . $table . '`', ARRAY_N);
                Assert::assertStringContainsString('ENGINE=InnoDB', $definition[1]);
                Assert::assertSame($transaction, (string) $wpdb->get_var('SELECT @@in_transaction'));
            }
            add_filter('pre_option_' . ModuleSettings::MODULE_SETTINGS_OPTION, $this->settingsFilter);
            ModuleSettings::getAllSettings(false);
            $router = new Router(App::getInstance());
            $router->prefix('customer-profile/licenses')->withPolicy('FluentCart\\App\\Http\\Policies\\CustomerFrontendPolicy')
                ->group(static function ($router): void {
                    $router->get('/', [CustomerProfileController::class, 'getLicenses']);
                });
            $router->registerRoutes();
        } catch (\Throwable $error) {
            $this->cleanup();
            throw $error;
        }
    }

    public function cleanup(): void
    {
        if (!$this->active) {
            return;
        }
        global $wpdb;
        $drops = [];
        try {
            remove_filter('pre_option_' . ModuleSettings::MODULE_SETTINGS_OPTION, $this->settingsFilter);
            $restoredCache = ModuleSettings::getAllSettings(false);
            $restoredSettings = get_option(ModuleSettings::MODULE_SETTINGS_OPTION, []);
        } finally {
            try {
                foreach ($this->tables as $table) {
                    $transaction = (string) $wpdb->get_var('SELECT @@in_transaction');
                    $result = $wpdb->query('DROP TEMPORARY TABLE IF EXISTS `' . $table . '`');
                    $after = (string) $wpdb->get_var('SELECT @@in_transaction');
                    $durable = $wpdb->get_var($wpdb->prepare(
                        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table
                    ));
                    $drops[] = [$result, $transaction, $after, $durable];
                }
            } finally {
                $this->tables = [];
                $GLOBALS['wp_rest_server'] = $this->server;
                $this->active = false;
            }
        }
        // Assertions report problems only after every temporary resource has been released.
        Assert::assertSame($this->originalCache, $restoredCache);
        Assert::assertSame($this->originalSettings, $restoredSettings);
        foreach ($drops as [$result, $transaction, $after, $durable]) {
            Assert::assertNotFalse($result);
            Assert::assertSame($transaction, $after);
            Assert::assertNull($durable);
        }
    }
}
