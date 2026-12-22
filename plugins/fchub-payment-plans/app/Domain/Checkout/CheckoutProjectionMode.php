<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

enum CheckoutProjectionMode: string
{
    case FullPayment = 'full_payment';
    case ManualPaymentLink = 'manual_payment_link';
    case ImmediateManualPaymentLink = 'immediate_manual_payment_link';
    case NativeSubscription = 'native_subscription';
    case Blocked = 'blocked';
}
