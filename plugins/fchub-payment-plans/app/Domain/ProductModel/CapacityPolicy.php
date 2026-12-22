<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

enum CapacityPolicy: string
{
    case None = 'none';
    case UseFluentCartStock = 'use_fluentcart_stock';
    case ManualNote = 'manual_note';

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
