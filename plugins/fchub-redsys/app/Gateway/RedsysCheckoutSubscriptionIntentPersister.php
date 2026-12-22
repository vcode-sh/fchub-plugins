<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;

final class RedsysCheckoutSubscriptionIntentPersister
{
    private readonly RedsysCheckoutFieldStore $fieldStore;

    public function __construct(?RedsysCheckoutFieldStore $fieldStore = null)
    {
        $this->fieldStore = $fieldStore ?? new RedsysCheckoutFieldStore();
    }

    public function persist(
        object $order,
        object $transaction,
        RedsysSubscriptionTokenizationIntent $intent
    ): void {
        $metadata = ['redsys_subscription_intent' => $intent->metadata()];

        $this->fieldStore->persistTransactionMeta($transaction, $metadata);
        $this->fieldStore->persistOrderConfig($order, $metadata);
    }
}
