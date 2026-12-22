<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntent;
use FChubRedsys\Subscription\RedsysSubscriptionTokenizationIntentBuilder;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FluentCart\App\Events\Subscription\SubscriptionActivated;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;

final class RedsysInitialSubscriptionActivator
{
    /**
     * Persist stored COF credential onto store-managed ('system') subscriptions before
     * StatusHelper::syncOrderStatuses() fires SubscriptionActivated so listeners see it immediately.
     */
    public function prepareStoreManagedCredential(object $transaction): void
    {
        $subscription = $this->resolveSubscription($transaction);
        if (!$subscription instanceof Subscription || !$this->belongsToRedsys($subscription)) {
            return;
        }

        if ($this->isRenewalOrderTransaction($transaction)) {
            return;
        }

        if (strtolower(ObjectAccess::getString($subscription, 'collection_method')) !== 'system') {
            return;
        }

        $storedCredential = $this->resolveStoredCredential($transaction);
        if (!$storedCredential instanceof RedsysStoredCredential) {
            return;
        }

        $this->persistStoreManagedCredential($subscription, $transaction, $storedCredential);
    }

    public function activate(object $transaction): void
    {
        $subscription = $this->resolveSubscription($transaction);

        if (!$subscription instanceof Subscription || !$this->belongsToRedsys($subscription)) {
            return;
        }

        if ($this->isRenewalOrderTransaction($transaction)) {
            $this->handleRenewalOrderCredentialSync($subscription, $transaction);

            return;
        }

        $collectionMethod = strtolower(ObjectAccess::getString($subscription, 'collection_method'));
        if ($collectionMethod === 'system') {
            $this->handleSystemInitialSubscription($subscription, $transaction);

            return;
        }

        if (!$this->canRunInitialActivation($subscription)) {
            return;
        }

        $intent = $this->resolveActivationIntent($transaction);
        $storedCredential = $this->resolveStoredCredential($transaction);

        if ($intent === [] || !$storedCredential instanceof RedsysStoredCredential) {
            $meta = ObjectAccess::getArray($transaction, 'meta');
            if (($meta['redsys_deferred_stored_credential'] ?? '') === 'yes') {
                return;
            }

            $this->activateWithoutStoredCredential($subscription, $transaction, $intent !== []);

            return;
        }

        $oldStatus = ObjectAccess::getString($subscription, 'status');
        $reference = $this->resolveSubscriptionReference($subscription, $transaction, $intent);
        $intent = $this->withSubscriptionReference($intent, $reference);
        $protectedStoredCredential = $storedCredential->toArrayForBinding(
            $this->storedCredentialBinding($subscription, $transaction, $reference)
        );

        $initialSchedule = $this->resolveInitialSchedule($subscription);
        $updateArgs = [
            'status' => $initialSchedule['status'],
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'meta' => array_filter([
                'redsys_subscription_reference' => $reference,
                'redsys_subscription_intent' => $intent,
                Constants::META_STORED_CREDENTIAL => $protectedStoredCredential,
                'active_payment_method' => $this->buildActivePaymentMethod($transaction, $storedCredential),
            ], static fn (mixed $value): bool => $value !== '' && $value !== []),
        ];

        if ($reference !== '' && $collectionMethod !== 'manual') {
            $updateArgs['vendor_subscription_id'] = $reference;
        }

        if ($initialSchedule['trial_ends_at'] !== '') {
            $updateArgs['trial_ends_at'] = $initialSchedule['trial_ends_at'];
        }

        if ($initialSchedule['next_billing_date'] !== '') {
            $updateArgs['next_billing_date'] = $initialSchedule['next_billing_date'];
        }

        $subscription = SubscriptionService::syncSubscriptionStates($subscription, $updateArgs);
        $newStatus = ObjectAccess::getString($subscription, 'status');

        if (
            $oldStatus !== $newStatus
            && in_array($newStatus, [Status::SUBSCRIPTION_ACTIVE, Status::SUBSCRIPTION_TRIALING], true)
        ) {
            $this->dispatchActivated($subscription, $transaction);
        }
    }

    private function resolveSubscription(object $transaction): ?Subscription
    {
        $subscriptionId = ObjectAccess::getString($transaction, 'subscription_id');

        if ($subscriptionId === '' || $subscriptionId === '0' || !class_exists(Subscription::class)) {
            return null;
        }

        $queryId = ctype_digit($subscriptionId) ? (int) $subscriptionId : $subscriptionId;
        $subscription = Subscription::query()->where('id', $queryId)->first();

        return $subscription instanceof Subscription ? $subscription : null;
    }

    private function belongsToRedsys(Subscription $subscription): bool
    {
        $currentMethod = ObjectAccess::getString($subscription, 'current_payment_method');

        return $currentMethod === '' || $currentMethod === Constants::GATEWAY_SLUG;
    }

    private function canRunInitialActivation(Subscription $subscription): bool
    {
        return in_array(
            ObjectAccess::getString($subscription, 'status'),
            [
                '',
                Status::SUBSCRIPTION_PENDING,
                Status::SUBSCRIPTION_INTENDED,
                Status::SUBSCRIPTION_AUTHENTICATED,
                Status::SUBSCRIPTION_CREATED,
            ],
            true
        );
    }

    /**
     * @param array<string, string> $intent
     */
    private function resolveSubscriptionReference(Subscription $subscription, object $transaction, array $intent): string
    {
        $metaReference = trim((string) $subscription->getMeta('redsys_subscription_reference', ''));

        foreach (
            [
                $metaReference,
                ObjectAccess::getString($subscription, 'vendor_subscription_id'),
                $intent[RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_REFERENCE] ?? '',
                ObjectAccess::getString($subscription, 'uuid'),
                ObjectAccess::getString($subscription, 'id'),
            ] as $reference
        ) {
            if ($reference !== '') {
                return $reference;
            }
        }

        return '';
    }

    /**
     * @return array<string, string>
     */
    private function resolveActivationIntent(object $transaction): array
    {
        $candidate = ObjectAccess::getArray($transaction, 'meta')['redsys_subscription_intent'] ?? [];

        if (!is_array($candidate)) {
            return [];
        }

        $intent = [];

        foreach ($candidate as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }

            $value = trim((string) $value);

            if ($value !== '') {
                $intent[(string) $key] = $value;
            }
        }

        if (
            ($intent[RedsysSubscriptionTokenizationIntent::META_PHASE] ?? '')
            !== RedsysSubscriptionTokenizationIntentBuilder::PHASE_INITIAL
        ) {
            return [];
        }

        if (
            ($intent[RedsysSubscriptionTokenizationIntent::META_RENEWAL_CHANNEL] ?? '')
            !== RedsysSubscriptionTokenizationIntentBuilder::RENEWAL_CHANNEL
        ) {
            return [];
        }

        if (
            ($intent[RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_ID] ?? '')
            !== ObjectAccess::getString($transaction, 'subscription_id')
        ) {
            return [];
        }

        $storedTransactionUuid = $intent[RedsysSubscriptionTokenizationIntent::META_TRANSACTION_UUID] ?? '';
        $transactionUuid = ObjectAccess::getString($transaction, 'uuid');

        if ($storedTransactionUuid !== '' && $transactionUuid !== '' && $storedTransactionUuid !== $transactionUuid) {
            return [];
        }

        $storedOrderReference = $intent[RedsysSubscriptionTokenizationIntent::META_ORDER_REFERENCE] ?? '';
        $transactionOrderReference = (string) (
            ObjectAccess::getArray($transaction, 'meta')[Constants::META_ORDER_REFERENCE] ?? ''
        );

        if (
            $storedOrderReference !== ''
            && $transactionOrderReference !== ''
            && strtoupper($storedOrderReference) !== strtoupper($transactionOrderReference)
        ) {
            return [];
        }

        return $intent;
    }

    /**
     * @param array<string, string> $intent
     * @return array<string, string>
     */
    private function withSubscriptionReference(array $intent, string $reference): array
    {
        if ($reference !== '') {
            $intent[RedsysSubscriptionTokenizationIntent::META_SUBSCRIPTION_REFERENCE] = $reference;
        }

        return $intent;
    }

    private function resolveStoredCredential(object $transaction): ?RedsysStoredCredential
    {
        $candidate = ObjectAccess::getArray($transaction, 'meta')[Constants::META_STORED_CREDENTIAL] ?? null;

        if (!is_array($candidate)) {
            return null;
        }

        try {
            $credential = RedsysStoredCredential::fromArray($candidate);
        } catch (\Throwable) {
            return null;
        }

        if ($credential->cofTransactionId() === null) {
            return null;
        }

        return $credential;
    }

    /**
     * @return array{status: string, trial_ends_at: string, next_billing_date: string}
     */
    private function resolveInitialSchedule(Subscription $subscription): array
    {
        $existingNextBilling = ObjectAccess::getString($subscription, 'next_billing_date');
        $trialEndsAt = ObjectAccess::getString($subscription, 'trial_ends_at');
        $trialTimestamp = $trialEndsAt !== '' ? strtotime($trialEndsAt) : false;

        if (is_int($trialTimestamp) && $trialTimestamp > time()) {
            return [
                'status' => Status::SUBSCRIPTION_TRIALING,
                'trial_ends_at' => '',
                'next_billing_date' => $existingNextBilling === '' ? $trialEndsAt : '',
            ];
        }

        $config = ObjectAccess::getArray($subscription, 'config');
        $isSimulatedTrial = ($config['is_trial_days_simulated'] ?? 'no') === 'yes';
        $trialDays = ObjectAccess::getInt($subscription, 'trial_days', 0);

        if ($trialDays > 0 && !$isSimulatedTrial) {
            $computedTrialEndsAt = gmdate('Y-m-d H:i:s', time() + ($trialDays * 86400));

            return [
                'status' => Status::SUBSCRIPTION_TRIALING,
                'trial_ends_at' => $computedTrialEndsAt,
                'next_billing_date' => $existingNextBilling === '' ? $computedTrialEndsAt : '',
            ];
        }

        $nextBillingDate = $existingNextBilling === '' ? $this->guessNextBillingDate($subscription) : '';

        return [
            'status' => Status::SUBSCRIPTION_ACTIVE,
            'trial_ends_at' => '',
            'next_billing_date' => $nextBillingDate,
        ];
    }

    private function guessNextBillingDate(Subscription $subscription): string
    {
        return trim($subscription->guessNextBillingDate());
    }

    /**
     * @return array<string, mixed>
     */
    private function buildActivePaymentMethod(
        object $transaction,
        ?RedsysStoredCredential $storedCredential = null
    ): array {
        $context = ObjectAccess::getArray($transaction, 'meta')[Constants::META_GATEWAY_CONTEXT] ?? [];

        if (!is_array($context)) {
            $context = [];
        }

        $method = [
            'method' => Constants::GATEWAY_SLUG,
            'type' => 'card',
            'brand' => $context['card_brand'] ?? null,
            'last_four' => $context['card_last4'] ?? null,
            'details' => array_filter([
                'method' => Constants::GATEWAY_SLUG,
                'brand' => $context['card_brand'] ?? null,
                'last_4' => $context['card_last4'] ?? null,
                'card_type' => $context['card_type'] ?? null,
                'card_typology' => $context['card_typology'] ?? null,
                'card_country' => $context['card_country'] ?? null,
                'card_number_masked' => $context['card_number_masked'] ?? null,
                'processed_pay_method' => $context['processed_pay_method'] ?? null,
            ]),
            'billing_details' => [
                'name' => null,
                'email' => null,
                'phone' => null,
                'address' => [
                    'country' => null,
                    'postal_code' => null,
                    'line1' => null,
                    'line2' => null,
                    'city' => null,
                    'state' => null,
                ],
            ],
        ];

        if ($storedCredential instanceof RedsysStoredCredential) {
            // Opaque non-secret reference required by FluentCart SystemChargeService::promoteToSystem().
            $method['vendor_method_id'] = 'redsys_cof:' . hash('sha256', $storedCredential->merchantIdentifier());
        }

        return $method;
    }

    /**
     * @return array<string, string>
     */
    private function storedCredentialBinding(
        Subscription $subscription,
        object $transaction,
        string $subscriptionReference
    ): array {
        $meta = ObjectAccess::getArray($transaction, 'meta');
        $gatewayContext = $meta[Constants::META_GATEWAY_CONTEXT] ?? [];
        if (!is_array($gatewayContext)) {
            $gatewayContext = [];
        }

        return array_filter([
            'scope' => 'subscription',
            'subscription_id' => ObjectAccess::getString($subscription, 'id'),
            'subscription_reference' => $subscriptionReference,
            'mode' => (string) ($meta[Constants::META_PAYMENT_MODE] ?? $gatewayContext['payment_mode'] ?? ''),
            'merchant_code' => (string) ($meta[Constants::META_MERCHANT_CODE] ?? $gatewayContext['merchant_code'] ?? ''),
            'terminal' => (string) ($meta[Constants::META_TERMINAL] ?? $gatewayContext['terminal'] ?? ''),
            'signature_key_fingerprint' => (string) (
                $meta[Constants::META_SIGNATURE_KEY_FINGERPRINT]
                ?? $gatewayContext['signature_key_fingerprint']
                ?? ''
            ),
        ], static fn (string $value): bool => $value !== '');
    }

    private function activateWithoutStoredCredential(
        Subscription $subscription,
        object $transaction,
        bool $hadTokenizationIntent
    ): void {
        $oldStatus = ObjectAccess::getString($subscription, 'status');
        $initialSchedule = $this->resolveInitialSchedule($subscription);
        $updateArgs = [
            'status' => $initialSchedule['status'],
            'current_payment_method' => Constants::GATEWAY_SLUG,
            'collection_method' => 'manual',
            'meta' => [
                'active_payment_method' => $this->buildActivePaymentMethod($transaction),
            ],
        ];

        if ($initialSchedule['trial_ends_at'] !== '') {
            $updateArgs['trial_ends_at'] = $initialSchedule['trial_ends_at'];
        }

        if ($initialSchedule['next_billing_date'] !== '') {
            $updateArgs['next_billing_date'] = $initialSchedule['next_billing_date'];
        }

        $subscription = SubscriptionService::syncSubscriptionStates($subscription, $updateArgs);

        if ($hadTokenizationIntent) {
            $subscription->addLog(
                'Switched to manual renewal (no COF token)',
                'Redsys authorised the initial payment without returning a stored card token (COF), '
                . 'e.g. Bizum or non-COF terminal. Renewals will be collected manually.',
                'warning'
            );
        }

        $newStatus = ObjectAccess::getString($subscription, 'status');
        if (
            $oldStatus !== $newStatus
            && in_array($newStatus, [Status::SUBSCRIPTION_ACTIVE, Status::SUBSCRIPTION_TRIALING], true)
        ) {
            $this->dispatchActivated($subscription, $transaction);
        }
    }

    private function dispatchActivated(Subscription $subscription, object $transaction): void
    {
        $order = ObjectAccess::get($transaction, 'order');
        $customer = is_object($order) ? ObjectAccess::get($order, 'customer') : null;

        if (class_exists(SubscriptionActivated::class)) {
            (new SubscriptionActivated($subscription, is_object($order) ? $order : null, is_object($customer) ? $customer : null))
                ->dispatch();

            return;
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- This intentionally dispatches FluentCart's external subscription lifecycle hook.
        do_action('fluent_cart/subscription_activated', [
            'subscription' => $subscription,
            'order' => is_object($order) ? $order : null,
            'customer' => is_object($customer) ? $customer : null,
            'meta' => [],
        ]);
    }

    private function handleSystemInitialSubscription(Subscription $subscription, object $transaction): void
    {
        $storedCredential = $this->resolveStoredCredential($transaction);

        if ($storedCredential instanceof RedsysStoredCredential) {
            $this->persistStoreManagedCredential($subscription, $transaction, $storedCredential);

            if ($this->canRunInitialActivation($subscription)) {
                $oldStatus = ObjectAccess::getString($subscription, 'status');
                $initialSchedule = $this->resolveInitialSchedule($subscription);
                $updateArgs = [
                    'status' => $initialSchedule['status'],
                    'current_payment_method' => Constants::GATEWAY_SLUG,
                ];
                if ($initialSchedule['trial_ends_at'] !== '') {
                    $updateArgs['trial_ends_at'] = $initialSchedule['trial_ends_at'];
                }
                if ($initialSchedule['next_billing_date'] !== '') {
                    $updateArgs['next_billing_date'] = $initialSchedule['next_billing_date'];
                }

                $subscription = SubscriptionService::syncSubscriptionStates($subscription, $updateArgs);
                $newStatus = ObjectAccess::getString($subscription, 'status');
                if (
                    $oldStatus !== $newStatus
                    && in_array($newStatus, [Status::SUBSCRIPTION_ACTIVE, Status::SUBSCRIPTION_TRIALING], true)
                ) {
                    $this->dispatchActivated($subscription, $transaction);
                }
            }

            return;
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');
        if (($meta['redsys_deferred_stored_credential'] ?? '') === 'yes') {
            return;
        }

        if (is_array($subscription->getMeta(Constants::META_STORED_CREDENTIAL, null))) {
            return;
        }

        if ($this->canRunInitialActivation($subscription)) {
            $this->activateWithoutStoredCredential(
                $subscription,
                $transaction,
                is_array($meta['redsys_subscription_intent'] ?? null)
            );

            return;
        }

        $demoteReason = 'Redsys authorised the initial payment without returning a stored card token (COF), '
            . 'e.g. Bizum or non-COF terminal. Renewals will be collected manually.';
        $demoted = $this->invokeStaticIfCallable(
            'FluentCart\\App\\Modules\\Subscriptions\\Services\\SystemChargeService',
            'demoteToManual',
            [$subscription, $demoteReason]
        );
        if ($demoted === null) {
            SubscriptionService::syncSubscriptionStates($subscription, [
                'collection_method' => 'manual',
            ]);
            $subscription->addLog('Switched to manual renewal (no COF token)', $demoteReason, 'warning');
        }
    }

    private function handleRenewalOrderCredentialSync(Subscription $subscription, object $transaction): void
    {
        $storedCredential = $this->resolveStoredCredential($transaction);
        if (!$storedCredential instanceof RedsysStoredCredential) {
            return;
        }

        $collectionMethod = strtolower(ObjectAccess::getString($subscription, 'collection_method'));
        if ($collectionMethod === 'system') {
            $this->persistStoreManagedCredential($subscription, $transaction, $storedCredential);
            $this->invokeStaticIfCallable(
                'FluentCart\\App\\Modules\\Subscriptions\\Services\\SystemChargeService',
                'clearFailureState',
                [$subscription]
            );

            return;
        }

        if ($collectionMethod === 'manual' && $this->transactionConvertsToSystem($transaction)) {
            $activePaymentMethod = $this->persistStoreManagedCredential($subscription, $transaction, $storedCredential);
            $promoted = $this->invokeStaticIfCallable(
                'FluentCart\\App\\Modules\\Subscriptions\\Services\\SystemChargeService',
                'promoteToSystem',
                [$subscription, $activePaymentMethod, '', Constants::GATEWAY_SLUG]
            );
            if ($promoted === null) {
                SubscriptionService::syncSubscriptionStates($subscription, [
                    'collection_method' => 'system',
                    'current_payment_method' => Constants::GATEWAY_SLUG,
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function persistStoreManagedCredential(
        Subscription $subscription,
        object $transaction,
        RedsysStoredCredential $storedCredential
    ): array {
        $intent = $this->resolveActivationIntent($transaction);
        $reference = $this->resolveSubscriptionReference($subscription, $transaction, $intent);
        $protectedStoredCredential = $storedCredential->toArrayForBinding(
            $this->storedCredentialBinding($subscription, $transaction, $reference)
        );
        $activePaymentMethod = $this->buildActivePaymentMethod($transaction, $storedCredential);

        if ($reference !== '') {
            $subscription->updateMeta('redsys_subscription_reference', $reference);
        }
        if ($intent !== []) {
            $subscription->updateMeta('redsys_subscription_intent', $this->withSubscriptionReference($intent, $reference));
        }
        $subscription->updateMeta(Constants::META_STORED_CREDENTIAL, $protectedStoredCredential);
        $subscription->updateMeta('active_payment_method', $activePaymentMethod);

        return $activePaymentMethod;
    }

    private function isRenewalOrderTransaction(object $transaction): bool
    {
        $order = ObjectAccess::get($transaction, 'order');

        return is_object($order) && strtolower(ObjectAccess::getString($order, 'type')) === 'renewal';
    }

    private function transactionConvertsToSystem(object $transaction): bool
    {
        $viaMode = $this->invokeStaticIfCallable(
            'FluentCart\\App\\Modules\\Subscriptions\\Services\\SubscriptionManagementMode',
            'transactionConvertsToSystem',
            [$transaction]
        );
        if (is_bool($viaMode)) {
            return $viaMode;
        }

        $meta = ObjectAccess::getArray($transaction, 'meta');

        return ($meta['convert_to_system'] ?? '') === 'yes';
    }

    /**
     * @param list<mixed> $arguments
     */
    private function invokeStaticIfCallable(string $className, string $methodName, array $arguments): mixed
    {
        if (!class_exists($className)) {
            return null;
        }

        $callable = [$className, $methodName];
        if (!is_callable($callable)) {
            return null;
        }

        return $callable(...$arguments);
    }
}
