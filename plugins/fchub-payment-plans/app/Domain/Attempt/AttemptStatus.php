<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Attempt;

enum AttemptStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case RetryScheduled = 'retry_scheduled';
    case Abandoned = 'abandoned';

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom($slug);
    }
}
