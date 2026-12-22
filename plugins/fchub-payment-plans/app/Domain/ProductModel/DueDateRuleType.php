<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

enum DueDateRuleType: string
{
    case FixedDate = 'fixed_date';
    case DaysBeforeEvent = 'days_before_event';
    case DaysAfterPurchase = 'days_after_purchase';

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom($slug);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
