<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\OrderModel;

enum PaymentPlanOrderRole: string
{
    case Deposit = 'deposit';
    case Balance = 'balance';
    case RenewalBalance = 'renewal_balance';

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
