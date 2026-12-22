<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\I18n;

use FChubPaymentPlans\Domain\Config\CollectionMode;

final class CollectionModeLabelProvider
{
    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return [
            CollectionMode::ManualOnly->value => 'Manual payment link only',
            CollectionMode::PreferAuto->value => 'Automatic when available, manual fallback',
            CollectionMode::RequireAuto->value => 'Require automatic collection',
        ];
    }

    public function label(CollectionMode|string $mode): string
    {
        $code = $mode instanceof CollectionMode ? $mode->value : $mode;

        return $this->labels()[$code] ?? 'Unknown collection mode';
    }
}
