<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\DueDate;

enum LatePurchaseAction: string
{
    case ContinuePlan = 'continue_plan';
    case PayFullNow = 'pay_full_now';
    case BlockCheckout = 'block_checkout';
    case CreateImmediateBalanceLink = 'create_immediate_balance_link';
}
