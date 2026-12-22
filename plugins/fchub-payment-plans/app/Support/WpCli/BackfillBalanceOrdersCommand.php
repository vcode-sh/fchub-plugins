<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support\WpCli;

use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;

final readonly class BackfillBalanceOrdersCommand
{
    public function __construct(private ScheduleRecoveryService $recovery)
    {
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $assocArgs
     */
    public function __invoke(array $args, array $assocArgs): void
    {
        unset($args);

        $limit = isset($assocArgs['limit']) && is_numeric($assocArgs['limit'])
            ? max(1, (int) $assocArgs['limit'])
            : 0;

        $result = $this->recovery->backfillNativeBalanceOrders($limit);

        if (! class_exists('\\WP_CLI')) {
            return;
        }

        $wpCliClass = '\\WP_CLI';
        $wpCliClass::success(sprintf(
            'Backfill finished. Processed %1$d schedules, created %2$d balance orders, reused %3$d, skipped %4$d.',
            (int) $result['processed'],
            (int) $result['created'],
            (int) $result['reused'],
            (int) $result['skipped'],
        ));
    }
}
