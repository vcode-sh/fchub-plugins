<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\I18n;

use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;

final class StatusLabelProvider
{
    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return [
            ScheduleStatus::Draft->value => 'Draft',
            ScheduleStatus::Pending->value => 'Pending',
            ScheduleStatus::AutoScheduled->value => 'Automatic collection scheduled',
            ScheduleStatus::Due->value => 'Due',
            ScheduleStatus::Processing->value => 'Processing',
            ScheduleStatus::Paid->value => 'Paid',
            ScheduleStatus::Failed->value => 'Failed',
            ScheduleStatus::RetryScheduled->value => 'Retry scheduled',
            ScheduleStatus::ManualRequired->value => 'Manual payment required',
            ScheduleStatus::Overdue->value => 'Overdue',
            ScheduleStatus::Canceled->value => 'Canceled',
            ScheduleStatus::Expired->value => 'Expired',
        ];
    }

    public function label(ScheduleStatus|string $status): string
    {
        $code = $status instanceof ScheduleStatus ? $status->value : $status;

        return $this->labels()[$code] ?? 'Unknown status';
    }
}
