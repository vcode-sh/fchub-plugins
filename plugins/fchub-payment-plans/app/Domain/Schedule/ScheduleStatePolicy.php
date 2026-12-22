<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Domain\Checkout\CheckoutProjectionMode;

final readonly class ScheduleStatePolicy
{
    public function statusAfterDepositSuccess(CheckoutProjectionMode|string $projectionMode): ScheduleStatus
    {
        $mode = $projectionMode instanceof CheckoutProjectionMode ? $projectionMode->value : $projectionMode;

        return $mode === CheckoutProjectionMode::NativeSubscription->value
            ? ScheduleStatus::AutoScheduled
            : ScheduleStatus::Pending;
    }

    public function statusAfterPreBalanceRefund(ScheduleStatus|string $currentStatus): ScheduleStatus
    {
        return $this->preBalanceCanceledTarget($currentStatus);
    }

    public function statusAfterPreBalanceCancel(ScheduleStatus|string $currentStatus): ScheduleStatus
    {
        return $this->preBalanceCanceledTarget($currentStatus);
    }

    private function preBalanceCanceledTarget(ScheduleStatus|string $currentStatus): ScheduleStatus
    {
        $status = $currentStatus instanceof ScheduleStatus
            ? $currentStatus
            : ScheduleStatus::fromSlug($currentStatus);

        if ($status === null) {
            return ScheduleStatus::Canceled;
        }

        return match ($status) {
            ScheduleStatus::Paid,
            ScheduleStatus::Canceled,
            ScheduleStatus::Expired => $status,
            default => ScheduleStatus::Canceled,
        };
    }
}
