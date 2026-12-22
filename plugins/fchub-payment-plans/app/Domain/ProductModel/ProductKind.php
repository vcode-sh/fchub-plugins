<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

enum ProductKind: string
{
    case Deposit = 'deposit';
    case Event = 'event';
    case Trip = 'trip';
    case Course = 'course';
    case Booking = 'booking';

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
