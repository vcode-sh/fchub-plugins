<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

enum CollectionMode: string
{
    case ManualOnly = 'manual_only';
    case PreferAuto = 'prefer_auto';
    case RequireAuto = 'require_auto';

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
