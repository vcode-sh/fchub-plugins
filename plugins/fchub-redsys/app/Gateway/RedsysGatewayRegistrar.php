<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

final class RedsysGatewayRegistrar
{
    /**
     * @param array<string, mixed> $data
     */
    public function register(array $data): void
    {
        $gatewayManager = $data['gatewayManager'] ?? null;

        if (!is_object($gatewayManager) || !method_exists($gatewayManager, 'register')) {
            return;
        }

        $gatewayManager->register(Constants::GATEWAY_SLUG, new RedsysGateway());
    }
}
