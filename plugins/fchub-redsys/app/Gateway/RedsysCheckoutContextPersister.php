<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntentBuilder;

final class RedsysCheckoutContextPersister
{
    private readonly RedsysCheckoutOrderReferenceResolver $orderReferenceResolver;

    private readonly RedsysCheckoutSubscriptionIntentPersister $subscriptionIntentPersister;

    private readonly RedsysCheckoutHandoffStatePersister $handoffStatePersister;

    public function __construct(
        RedsysSettings $settings,
        ?RedsysCheckoutOrderReferenceResolver $orderReferenceResolver = null,
        ?RedsysCheckoutSubscriptionIntentPersister $subscriptionIntentPersister = null,
        ?RedsysCheckoutHandoffStatePersister $handoffStatePersister = null,
        ?RedsysCheckoutFieldStore $fieldStore = null,
        ?RedsysCheckoutContextStateBuilder $stateBuilder = null,
        ?RedsysSubscriptionTokenizationIntentBuilder $subscriptionIntentBuilder = null
    ) {
        $fieldStore ??= new RedsysCheckoutFieldStore();
        $stateBuilder ??= new RedsysCheckoutContextStateBuilder();
        $subscriptionIntentBuilder ??= new RedsysSubscriptionTokenizationIntentBuilder($settings);
        $this->subscriptionIntentPersister = $subscriptionIntentPersister
            ?? new RedsysCheckoutSubscriptionIntentPersister($fieldStore);
        $this->orderReferenceResolver = $orderReferenceResolver
            ?? new RedsysCheckoutOrderReferenceResolver(
                $settings,
                $fieldStore,
                $stateBuilder,
                $this->subscriptionIntentPersister,
                $subscriptionIntentBuilder
            );
        $this->handoffStatePersister = $handoffStatePersister
            ?? new RedsysCheckoutHandoffStatePersister($settings, $fieldStore, $stateBuilder);
    }

    /**
     * @param object $order
     * @param object $transaction
     * @param object|null $subscription
     */
    public function resolveOrderReference(
        object $order,
        object $transaction,
        ?object $subscription = null,
        ?string $mode = null,
        bool $rotateOnRetry = false
    ): string {
        return $this->orderReferenceResolver->resolve($order, $transaction, $subscription, $mode, $rotateOnRetry);
    }

    public function persistSubscriptionIntentMetadata(
        object $order,
        object $transaction,
        RedsysSubscriptionTokenizationIntent $intent
    ): void {
        $this->subscriptionIntentPersister->persist($order, $transaction, $intent);
    }

    public function issueHandoffAccessToken(
        object $order,
        object $transaction,
        string $orderReference,
        string $mode
    ): string {
        return $this->handoffStatePersister->issueAccessToken(
            $order,
            $transaction,
            $orderReference,
            $mode
        );
    }

    public function persistHandoffState(
        object $order,
        object $transaction,
        string $orderReference,
        string $encodedParameters,
        string $mode
    ): void {
        $this->handoffStatePersister->persist(
            $order,
            $transaction,
            $orderReference,
            $encodedParameters,
            $mode
        );
    }
}
