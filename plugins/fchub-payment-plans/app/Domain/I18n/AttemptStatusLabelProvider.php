<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\I18n;

use FChubPaymentPlans\Domain\Attempt\AttemptStatus;

final class AttemptStatusLabelProvider
{
    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return [
            AttemptStatus::Pending->value => 'Pending',
            AttemptStatus::Processing->value => 'Processing',
            AttemptStatus::Succeeded->value => 'Succeeded',
            AttemptStatus::Failed->value => 'Failed',
            AttemptStatus::RetryScheduled->value => 'Retry scheduled',
            AttemptStatus::Abandoned->value => 'Abandoned',
        ];
    }

    public function label(AttemptStatus|string $status): string
    {
        $code = $status instanceof AttemptStatus ? $status->value : $status;

        return $this->labels()[$code] ?? 'Unknown attempt status';
    }
}
