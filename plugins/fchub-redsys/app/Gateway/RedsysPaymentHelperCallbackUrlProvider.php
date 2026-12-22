<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;
use FluentCart\App\Services\Payments\PaymentHelper;

final class RedsysPaymentHelperCallbackUrlProvider implements RedsysCallbackUrlProviderInterface
{
    public function getCallbackUrl(): string
    {
        $listenerUrl = (new PaymentHelper(Constants::GATEWAY_SLUG))->listenerUrl();

        return (string) ($listenerUrl['listener_url'] ?? '');
    }
}
