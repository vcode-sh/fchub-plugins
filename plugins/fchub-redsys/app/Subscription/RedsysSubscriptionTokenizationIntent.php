<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

final class RedsysSubscriptionTokenizationIntent
{
    public const META_PHASE = 'redsys_subscription_phase';
    public const META_SUBSCRIPTION_ID = 'redsys_subscription_id';
    public const META_SUBSCRIPTION_REFERENCE = 'redsys_subscription_reference';
    public const META_TRANSACTION_UUID = 'redsys_transaction_uuid';
    public const META_ORDER_REFERENCE = 'redsys_order_reference';
    public const META_RENEWAL_CHANNEL = 'redsys_renewal_channel';

    /**
     * @param array<string, string> $merchantParameters
     * @param array<string, string> $metadata
     */
    public function __construct(
        private readonly array $merchantParameters,
        private readonly array $metadata
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function merchantParameters(): array
    {
        return $this->merchantParameters;
    }

    /**
     * @return array<string, string>
     */
    public function metadata(): array
    {
        return $this->metadata;
    }
}
