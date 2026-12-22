<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;
use FChubPaymentPlans\Support\Constants;

final readonly class PaymentPlanOrderMeta
{
    /**
     * @param array<string, mixed> $snapshot
     */
    public function writeDeposit(object $order, array $snapshot, int $scheduleId): void
    {
        if (! method_exists($order, 'updateMeta')) {
            return;
        }

        if ($scheduleId > 0) {
            $order->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        }

        $order->updateMeta(Constants::ORDER_META_SNAPSHOT, $snapshot);
        $order->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Deposit->value);
    }

    public function writeSubscription(mixed $subscription, int $scheduleId): void
    {
        if (is_object($subscription) && method_exists($subscription, 'updateMeta')) {
            $subscription->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     */
    public function writeRenewal(object $order, int $scheduleId, array $snapshot = []): void
    {
        if (! method_exists($order, 'updateMeta')) {
            return;
        }

        $order->updateMeta(Constants::ORDER_META_SCHEDULE_ID, $scheduleId);
        $order->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::RenewalBalance->value);
        if ($snapshot !== []) {
            $order->updateMeta(Constants::ORDER_META_SNAPSHOT, $snapshot);
        }
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $checkout
     */
    public function writeBalance(object $order, array $schedule, array $snapshot, array $checkout): void
    {
        if (! method_exists($order, 'updateMeta')) {
            return;
        }

        $order->updateMeta(Constants::ORDER_META_SCHEDULE_ID, (int) ($schedule['id'] ?? 0));
        $order->updateMeta(Constants::ORDER_META_SNAPSHOT, $snapshot);
        $order->updateMeta(Constants::ORDER_META_ROLE, PaymentPlanOrderRole::Balance->value);
        $order->updateMeta(Constants::BALANCE_ORDER_META_CHECKOUT, $checkout);
    }

    public function role(object $order): ?PaymentPlanOrderRole
    {
        $role = method_exists($order, 'getMeta') ? $order->getMeta(Constants::ORDER_META_ROLE, '') : '';

        return is_scalar($role) ? PaymentPlanOrderRole::fromSlug((string) $role) : null;
    }

    public function scheduleId(object $order): int
    {
        $scheduleId = method_exists($order, 'getMeta') ? $order->getMeta(Constants::ORDER_META_SCHEDULE_ID, 0) : 0;

        return is_numeric($scheduleId) ? (int) $scheduleId : 0;
    }
}
