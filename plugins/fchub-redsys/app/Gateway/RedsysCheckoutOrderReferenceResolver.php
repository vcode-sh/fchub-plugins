<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysOrderReference;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntentBuilder;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysCheckoutOrderReferenceResolver
{
    private readonly RedsysCheckoutFieldStore $fieldStore;

    private readonly RedsysCheckoutContextStateBuilder $stateBuilder;

    private readonly RedsysCheckoutSubscriptionIntentPersister $subscriptionIntentPersister;

    private readonly RedsysSubscriptionTokenizationIntentBuilder $subscriptionIntentBuilder;

    public function __construct(
        private readonly RedsysSettings $settings,
        ?RedsysCheckoutFieldStore $fieldStore = null,
        ?RedsysCheckoutContextStateBuilder $stateBuilder = null,
        ?RedsysCheckoutSubscriptionIntentPersister $subscriptionIntentPersister = null,
        ?RedsysSubscriptionTokenizationIntentBuilder $subscriptionIntentBuilder = null
    ) {
        $this->fieldStore = $fieldStore ?? new RedsysCheckoutFieldStore();
        $this->stateBuilder = $stateBuilder ?? new RedsysCheckoutContextStateBuilder();
        $this->subscriptionIntentPersister = $subscriptionIntentPersister
            ?? new RedsysCheckoutSubscriptionIntentPersister($this->fieldStore);
        $this->subscriptionIntentBuilder = $subscriptionIntentBuilder
            ?? new RedsysSubscriptionTokenizationIntentBuilder($settings);
    }

    /**
     * @param object $order
     * @param object $transaction
     * @param object|null $subscription
     */
    public function resolve(
        object $order,
        object $transaction,
        ?object $subscription = null,
        ?string $mode = null,
        bool $rotateOnRetry = false
    ): string {
        $mode ??= $this->settings->getMode();
        $transactionMeta = ObjectAccess::getArray($transaction, 'meta');
        $existingReference = trim((string) ($transactionMeta[Constants::META_ORDER_REFERENCE] ?? ''));
        $storedAttempt = max(0, (int) ($transactionMeta[Constants::META_ORDER_REFERENCE_ATTEMPT] ?? 0));
        $fcAttempt = max(0, (int) ($transactionMeta['payment_attempt'] ?? 0));

        if ($existingReference !== '' && (!$rotateOnRetry || !$this->shouldRotateOrderReference($transaction, $transactionMeta, $storedAttempt, $fcAttempt))) {
            $this->syncCheckoutContext($order, $transaction, $existingReference, $mode, $storedAttempt);
            RedsysOrderReference::assertValid($existingReference);
            $this->maybePersistSubscriptionIntent($order, $transaction, $subscription, $existingReference);

            return $existingReference;
        }

        $nextAttempt = $existingReference !== ''
            ? max($storedAttempt + 1, $fcAttempt)
            : $fcAttempt;

        $orderReference = RedsysOrderReference::fromTransaction(
            ObjectAccess::getString($transaction, 'uuid'),
            ObjectAccess::getInt($order, 'id'),
            $nextAttempt
        );

        $this->persistCheckoutContext($order, $transaction, $orderReference, $mode, $nextAttempt, $existingReference !== '');
        $this->maybePersistSubscriptionIntent($order, $transaction, $subscription, $orderReference);
        if ($subscription === null && $existingReference !== '') {
            $this->syncStoredSubscriptionIntentOrderReference($order, $transaction, $orderReference);
        }

        return $orderReference;
    }

    /**
     * @param array<string, mixed> $transactionMeta
     */
    private function shouldRotateOrderReference(
        object $transaction,
        array $transactionMeta,
        int $storedAttempt,
        int $fcAttempt
    ): bool {
        $status = ObjectAccess::getString($transaction, 'status');
        if ($status === 'succeeded') {
            return false;
        }

        if ($status === 'failed' || $fcAttempt > $storedAttempt) {
            return true;
        }

        $lastResponseCode = trim((string) ($transactionMeta[Constants::META_RESPONSE_CODE] ?? ''));
        if ($lastResponseCode !== '' && !RedsysResponseCodes::isPaymentAuthorised($lastResponseCode)) {
            return true;
        }

        return trim((string) ($transactionMeta[Constants::META_HANDOFF_RENDERED_AT] ?? '')) !== '';
    }

    private function maybePersistSubscriptionIntent(
        object $order,
        object $transaction,
        ?object $subscription,
        string $orderReference
    ): void {
        if ($subscription === null || $this->settings->get('enable_recurring') !== 'yes') {
            return;
        }

        $intent = $this->subscriptionIntentBuilder->build($subscription, $transaction, $orderReference);
        $this->subscriptionIntentPersister->persist($order, $transaction, $intent);
    }

    private function syncStoredSubscriptionIntentOrderReference(
        object $order,
        object $transaction,
        string $orderReference
    ): void {
        $transactionMeta = ObjectAccess::getArray($transaction, 'meta');
        $storedTransactionIntent = $transactionMeta['redsys_subscription_intent'] ?? null;

        if (is_array($storedTransactionIntent) && $storedTransactionIntent !== []) {
            $storedTransactionIntent[RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] = $orderReference;
            $this->fieldStore->persistTransactionMeta($transaction, [
                'redsys_subscription_intent' => $storedTransactionIntent,
            ]);
        }

        $orderConfig = ObjectAccess::getArray($order, 'config');
        $storedOrderIntent = $orderConfig['redsys_subscription_intent'] ?? null;

        if (is_array($storedOrderIntent) && $storedOrderIntent !== []) {
            $storedOrderIntent[RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] = $orderReference;
            $this->fieldStore->persistOrderConfig($order, [
                'redsys_subscription_intent' => $storedOrderIntent,
            ]);
        }
    }

    /**
     * @param object $order
     * @param object $transaction
     */
    private function syncCheckoutContext(
        object $order,
        object $transaction,
        string $orderReference,
        string $mode,
        int $attempt
    ): void {
        $merchantCode = $this->settings->getMerchantCodeForMode($mode);
        $terminal = $this->settings->getTerminalForMode($mode);
        $signatureKey = $this->settings->getSignatureKeyForMode($mode);
        $transactionUuid = ObjectAccess::getString($transaction, 'uuid');
        $extraMeta = $attempt > 0 ? [Constants::META_ORDER_REFERENCE_ATTEMPT => $attempt] : [];
        $extraConfig = $attempt > 0 ? [Constants::CONFIG_ORDER_REFERENCE_ATTEMPT => $attempt] : [];

        $this->fieldStore->syncTransactionMeta(
            $transaction,
            $this->stateBuilder->transactionState(
                $orderReference,
                $transactionUuid,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                $extraMeta
            )
        );
        $this->fieldStore->syncOrderConfig(
            $order,
            $this->stateBuilder->orderState(
                $orderReference,
                $transactionUuid,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                $extraConfig
            )
        );
    }

    /**
     * @param object $order
     * @param object $transaction
     */
    private function persistCheckoutContext(
        object $order,
        object $transaction,
        string $orderReference,
        string $mode,
        int $attempt,
        bool $isRotation
    ): void {
        $merchantCode = $this->settings->getMerchantCodeForMode($mode);
        $terminal = $this->settings->getTerminalForMode($mode);
        $signatureKey = $this->settings->getSignatureKeyForMode($mode);
        $transactionUuid = ObjectAccess::getString($transaction, 'uuid');
        $extraMeta = [];
        $extraConfig = [];

        if ($attempt > 0 || $isRotation) {
            $extraMeta[Constants::META_ORDER_REFERENCE_ATTEMPT] = $attempt;
            $extraConfig[Constants::CONFIG_ORDER_REFERENCE_ATTEMPT] = $attempt;
        }

        if ($isRotation) {
            $extraMeta[Constants::META_RESPONSE_CODE] = '';
            $extraMeta[Constants::META_FAILURE_REASON] = '';
            $extraMeta[Constants::META_HANDOFF_RENDERED_AT] = '';
        }

        $this->fieldStore->persistTransactionMeta(
            $transaction,
            $this->stateBuilder->transactionState(
                $orderReference,
                $transactionUuid,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                $extraMeta
            )
        );
        $this->fieldStore->persistOrderConfig(
            $order,
            $this->stateBuilder->orderState(
                $orderReference,
                $transactionUuid,
                $mode,
                $merchantCode,
                $terminal,
                $signatureKey,
                $extraConfig
            )
        );
    }
}
