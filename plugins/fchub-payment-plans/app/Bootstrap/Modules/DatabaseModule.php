<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Bootstrap\Services;
use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;
use FChubPaymentPlans\Storage\Migrations;
use FChubPaymentPlans\Support\WpCli\BackfillBalanceOrdersCommand;

final class DatabaseModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
        Services::register($container);
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        add_action('admin_init', static function () use ($container): void {
            if (function_exists('wp_doing_ajax') && wp_doing_ajax()) {
                return;
            }

            self::migrations($container)->migrate();
        });

        if (defined('WP_CLI') && WP_CLI && class_exists('\\WP_CLI')) {
            \WP_CLI::add_command(
                'fchub-payment-plans backfill-native-balance-orders',
                new BackfillBalanceOrdersCommand(self::scheduleRecovery($container)),
            );
        }
    }

    private static function migrations(ServiceContainer $container): Migrations
    {
        $migrations = $container->get(Migrations::class);
        if (! $migrations instanceof Migrations) {
            throw new \RuntimeException('Database migrations service is not registered.');
        }

        return $migrations;
    }

    private static function scheduleRecovery(ServiceContainer $container): ScheduleRecoveryService
    {
        $recovery = $container->get(ScheduleRecoveryService::class);
        if (! $recovery instanceof ScheduleRecoveryService) {
            throw new \RuntimeException('Schedule recovery service is not registered.');
        }

        return $recovery;
    }
}
