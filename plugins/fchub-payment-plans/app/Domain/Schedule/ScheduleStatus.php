<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

enum ScheduleStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case AutoScheduled = 'auto_scheduled';
    case Due = 'due';
    case Processing = 'processing';
    case Paid = 'paid';
    case Failed = 'failed';
    case RetryScheduled = 'retry_scheduled';
    case ManualRequired = 'manual_required';
    case Overdue = 'overdue';
    case Canceled = 'canceled';
    case Expired = 'expired';

    /**
     * Nothing may change a final schedule. "Expired" is not final: only the customer's payment link has ended,
     * so staff can still act on it and a confirmed payment still settles it.
     */
    public function isFinal(): bool
    {
        return $this === self::Paid || $this === self::Canceled;
    }

    /**
     * No job acts on a closed schedule by itself: it is final, or it waits for staff.
     */
    public function isClosed(): bool
    {
        return in_array($this, self::closed(), true);
    }

    /**
     * @return list<self>
     */
    public static function closed(): array
    {
        return [self::Paid, self::Canceled, self::Expired, self::Failed];
    }

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom($slug);
    }
}
