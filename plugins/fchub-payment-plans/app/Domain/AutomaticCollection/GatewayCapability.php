<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\AutomaticCollection;

enum GatewayCapability: string
{
    case Subscriptions = 'subscriptions';
    case SavedPaymentMethods = 'saved_payment_methods';
    case Refunds = 'refunds';
    case ManualCapture = 'manual_capture';

    public static function fromSlug(string $slug): ?self
    {
        return self::tryFrom($slug);
    }
}
