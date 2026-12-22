<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class Hooks
{
    public const MODULES = 'fchub_payment_plans/modules';

    /**
     * Fires once when a plan is settled, whether the customer paid or staff marked it paid. Passes the schedule row.
     */
    public const BALANCE_PAID = 'fchub_payment_plans/balance_paid';
}
