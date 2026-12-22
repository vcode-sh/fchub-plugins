<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\I18n;

use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapability;

final class GatewayCapabilityLabelProvider
{
    /**
     * @return array<string, string>
     */
    public function labels(): array
    {
        return [
            GatewayCapability::Subscriptions->value => 'Subscriptions',
            GatewayCapability::SavedPaymentMethods->value => 'Saved payment methods',
            GatewayCapability::Refunds->value => 'Refunds',
            GatewayCapability::ManualCapture->value => 'Manual capture',
        ];
    }

    public function label(GatewayCapability|string $capability): string
    {
        $code = $capability instanceof GatewayCapability ? $capability->value : $capability;

        return $this->labels()[$code] ?? 'Unknown gateway capability';
    }
}
