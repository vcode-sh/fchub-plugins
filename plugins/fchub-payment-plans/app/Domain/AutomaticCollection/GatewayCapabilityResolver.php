<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\AutomaticCollection;

final class GatewayCapabilityResolver
{
    public function supports(string $paymentMethod, GatewayCapability $capability): bool
    {
        if ($paymentMethod === '' || ! class_exists('\\FluentCart\\App\\Modules\\PaymentMethods\\Core\\GatewayManager')) {
            return false;
        }

        $gateway = \FluentCart\App\Modules\PaymentMethods\Core\GatewayManager::getInstance($paymentMethod);

        return is_object($gateway)
            && method_exists($gateway, 'has')
            && $gateway->has($capability->value) === true;
    }
}
