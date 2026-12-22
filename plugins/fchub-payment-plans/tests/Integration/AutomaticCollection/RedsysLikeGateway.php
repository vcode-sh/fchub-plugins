<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\AutomaticCollection;

final class RedsysLikeGateway extends MatrixGateway
{
    public string $privateSubscriptionAdapter = 'redsys-token-renewals';

    public function createRedsysRecurringCharge(): void
    {
    }
}
