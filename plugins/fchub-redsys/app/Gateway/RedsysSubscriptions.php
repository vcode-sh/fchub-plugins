<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysOrderReference;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLock;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLedger;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysMitRenewalResult;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalContextStore;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalProcessor;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalScheduler;
use FluentCart\App\Helpers\Status;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;
use FluentCart\App\Modules\PaymentMethods\Core\AbstractSubscriptionModule;

final class RedsysSubscriptions extends AbstractSubscriptionModule
{
    public function __construct(private readonly ?RedsysSettings $settings = null)
    {
    }

    /**
     * Redsys MIT renewals do not expose a remote subscription resource to cancel.
     * FluentCart still needs a truthful gateway module, so cancellation is local and immediate.
     *
     * @param mixed $vendorSubscriptionId
     * @param array<string, mixed> $args
     * @return array{status: string, canceled_at: string}
     */
    public function cancel($vendorSubscriptionId, $args = []): array
    {
        unset($vendorSubscriptionId);

        $subscriptionId = is_array($args) && isset($args['subscription_id']) && is_scalar($args['subscription_id'])
            ? trim((string) $args['subscription_id'])
            : '';

        if ($subscriptionId !== '') {
            (new RedsysSubscriptionRenewalScheduler())->unschedule($subscriptionId);
        }

        return [
            'status' => 'canceled',
            'canceled_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    /**
     * Redsys does not offer a remote subscription object to fetch. Re-sync therefore
     * maps the local MIT renewal runtime state back into the FluentCart subscription.
     *
     * @return mixed
     */
    public function reSyncSubscriptionFromRemote(Subscription $subscriptionModel)
    {
        if ($this->readString($subscriptionModel, 'current_payment_method') !== Constants::GATEWAY_SLUG) {
            return new \WP_Error(
                'invalid_payment_method',
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
                __('This subscription is not using Redsys as payment method.', Constants::TEXT_DOMAIN)
            );
        }

        if ($this->isGatewayManagedSubscription($subscriptionModel)) {
            $this->syncVendorReference($subscriptionModel);
        }

        $currentStatus = $this->readString($subscriptionModel, 'status');
        if (in_array($currentStatus, ['canceled', 'completed', 'paused'], true)) {
            return $subscriptionModel;
        }

        $lastOutcome = $this->readMeta($subscriptionModel, 'redsys_renewal_last_outcome');

        if (in_array($lastOutcome, ['retry', 'unknown_needs_review', 'remote_success_needs_review'], true)) {
            return SubscriptionService::syncSubscriptionStates($subscriptionModel, [
                'status' => Status::SUBSCRIPTION_FAILING,
            ]);
        }

        if ($lastOutcome === 'terminal_failure') {
            return SubscriptionService::syncSubscriptionStates($subscriptionModel, [
                'status' => Status::SUBSCRIPTION_EXPIRED,
                'next_billing_date' => null,
            ]);
        }

        if (
            $lastOutcome === 'success'
            && in_array(
                $currentStatus,
                [
                    Status::SUBSCRIPTION_ACTIVE,
                    Status::SUBSCRIPTION_TRIALING,
                    Status::SUBSCRIPTION_FAILING,
                    'past_due',
                ],
                true
            )
        ) {
            return SubscriptionService::syncSubscriptionStates($subscriptionModel, [
                'status' => Status::SUBSCRIPTION_ACTIVE,
            ]);
        }

        return SubscriptionService::syncSubscriptionStates($subscriptionModel);
    }

    public function ensureRecurringSchedulerBridge(): void
    {
        if (!$this->isRecurringEnabled()) {
            return;
        }

        $this->renewalProcessor();
    }

    public function handleScheduledRenewalSync(): void
    {
        if (
            !$this->isRecurringEnabled()
            || !class_exists(Subscription::class)
            || !function_exists('as_schedule_single_action')
        ) {
            return;
        }

        $chunkSize = 50;
        $lastId = 0;
        $scheduler = new RedsysSubscriptionRenewalScheduler();

        while (true) {
            $candidates = Subscription::query()
                ->where('current_payment_method', Constants::GATEWAY_SLUG)
                ->whereIn('status', [Status::SUBSCRIPTION_ACTIVE, Status::SUBSCRIPTION_TRIALING])
                ->where('id', '>', $lastId)
                ->whereNotIn('collection_method', ['system', 'manual'])
                ->with(['order'])
                ->orderBy('id', 'asc')
                ->limit($chunkSize)
                ->get();

            $processedInChunk = 0;
            $maxIdInChunk = $lastId;

            foreach ($candidates as $subscription) {
                $processedInChunk++;
                $currentId = ObjectAccess::getInt($subscription, 'id');
                if ($currentId > $maxIdInChunk) {
                    $maxIdInChunk = $currentId;
                }

                if ($subscription instanceof Subscription) {
                    $this->scheduleSubscriptionRenewal($subscription, $scheduler);
                }
            }

            if ($processedInChunk < $chunkSize || $maxIdInChunk <= $lastId) {
                break;
            }

            $lastId = $maxIdInChunk;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleSubscriptionActivated(array $data): void
    {
        $subscription = $this->resolveEventSubscription($data);

        if ($subscription !== null) {
            $this->scheduleSubscriptionRenewal($subscription);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleSubscriptionRenewed(array $data): void
    {
        $subscription = $this->resolveEventSubscription($data);

        if ($subscription !== null) {
            $this->scheduleSubscriptionRenewal($subscription);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function handleSubscriptionEnded(array $data): void
    {
        $subscription = $this->resolveEventSubscription($data);

        if ($subscription === null) {
            return;
        }

        $subscriptionId = ObjectAccess::getString($subscription, 'id');
        if ($subscriptionId !== '') {
            (new RedsysSubscriptionRenewalScheduler())->unschedule($subscriptionId);
        }
    }

    public function handleScheduledRenewal(
        int|string $subscriptionId,
        int $attempt = 1,
        string $contextId = ''
    ): void {
        if (!$this->isRecurringEnabled()) {
            return;
        }

        $subscription = $this->findSubscription($subscriptionId);
        if ($subscription === null || !$this->isRedsysSubscription($subscription)) {
            return;
        }

        if (!$this->isGatewayManagedSubscription($subscription)) {
            (new RedsysSubscriptionRenewalScheduler())->unschedule($subscriptionId);
            $this->maybeAddLog(
                $subscription,
                'Redsys MIT renewal skipped.',
                'Subscription billing is managed outside the Redsys gateway scheduler.',
                'info'
            );

            return;
        }

        if (!$this->isRenewableSubscriptionStatus($subscription)) {
            (new RedsysSubscriptionRenewalScheduler())->unschedule($subscriptionId);
            $this->maybeAddLog(
                $subscription,
                'Redsys MIT renewal skipped.',
                'Subscription is not in a renewable status.',
                'warning'
            );

            return;
        }

        $contextStore = new RedsysSubscriptionRenewalContextStore();
        $scheduler = new RedsysSubscriptionRenewalScheduler($contextStore);
        $context = $scheduler->getContext($subscriptionId, $attempt, $contextId);
        if ($context === null) {
            if ($contextStore->hasStoredContext($subscriptionId)) {
                $this->maybeAddLog(
                    $subscription,
                    'Redsys MIT renewal skipped.',
                    'This scheduled renewal action is stale and no longer matches the current renewal context.',
                    'warning'
                );

                return;
            }

            $this->renewalProcessor()->expireWithoutContext(
                $subscription,
                $attempt,
                'Stored renewal context is missing or no longer matches this scheduled action.'
            );
            $contextStore->delete($subscriptionId);

            return;
        }

        if ($contextStore->isProcessed($subscriptionId, $context)) {
            $this->maybeAddLog(
                $subscription,
                'Redsys MIT renewal skipped.',
                'This renewal context has already been processed.',
                'warning'
            );

            return;
        }

        try {
            $runtimeContext = $this->withRuntimeSignature($context);
        } catch (\InvalidArgumentException $exception) {
            $this->renewalProcessor()->expireAfterRetryExhaustion(
                $subscription,
                $context,
                $attempt,
                $exception->getMessage()
            );
            (new RedsysSubscriptionRenewalContextStore())->delete($subscriptionId);

            return;
        }

        if (!$this->canProcessRenewalInStoreMode($runtimeContext->mode())) {
            $this->rearmModeHeldRenewal($subscriptionId, $context);
            $this->maybeAddLog(
                $subscription,
                'Redsys MIT renewal held.',
                'Subscription payment mode does not match the current store mode. Will re-check daily.',
                'warning'
            );

            return;
        }

        $this->persistInitialStoredCredential($subscription, $runtimeContext);

        $credential = $this->resolveStoredCredential($subscription, $runtimeContext);
        if ($credential === null || $credential->cofTransactionId() === null) {
            $this->renewalProcessor()->expireAfterRetryExhaustion(
                $subscription,
                $runtimeContext,
                $attempt,
                'Stored Redsys credential is missing a COF transaction id for MIT renewal.'
            );
            (new RedsysSubscriptionRenewalContextStore())->delete($subscriptionId);

            return;
        }

        try {
            (new RedsysMitRenewalAttemptLock())->run($subscriptionId, $attempt, function () use (
                $subscription,
                $subscriptionId,
                $attempt,
                $contextStore,
                $scheduler,
                $context,
                $runtimeContext,
                $credential
            ): void {
                $attemptLedger = new RedsysMitRenewalAttemptLedger();
                if (!$attemptLedger->reserve($subscriptionId, $runtimeContext)) {
                    $this->maybeAddLog(
                        $subscription,
                        'Redsys MIT renewal skipped.',
                        'This renewal attempt was already submitted to Redsys and must be reviewed before another charge.',
                        'warning'
                    );

                    return;
                }

                $outcome = $this->renewalProcessor()->process($subscription, $runtimeContext, $credential, $attempt);

                if (($outcome['outcome'] ?? '') === 'retry') {
                    $attemptLedger->markRejected(
                        $subscriptionId,
                        $runtimeContext,
                        (string) ($outcome['response_code'] ?? '')
                    );
                    $retryDelay = max(60, (int) ($outcome['retry_delay'] ?? RedsysSubscriptionRenewalProcessor::DEFAULT_RETRY_DELAY));

                    try {
                        $scheduler->rescheduleRecoverableFailure($subscriptionId, $attempt, time() + $retryDelay);
                    } catch (\Throwable $scheduleException) {
                        $this->renewalProcessor()->expireAfterRetryExhaustion(
                            $subscription,
                            $runtimeContext,
                            $attempt,
                            $scheduleException->getMessage()
                        );
                        $contextStore->delete($subscriptionId);
                    }

                    return;
                }

                if (($outcome['outcome'] ?? '') === 'unknown_needs_review') {
                    $attemptLedger->markUnknown($subscriptionId, $runtimeContext, (string) ($outcome['reason'] ?? ''));
                    $contextStore->markProcessed($subscriptionId, $context);

                    return;
                }

                if (($outcome['outcome'] ?? '') === 'terminal_failure') {
                    $attemptLedger->markRejected(
                        $subscriptionId,
                        $runtimeContext,
                        (string) ($outcome['response_code'] ?? '')
                    );
                    (new RedsysSubscriptionRenewalContextStore())->delete($subscriptionId);

                    return;
                }

                if (($outcome['outcome'] ?? '') === 'remote_success_needs_review') {
                    $attemptLedger->markRemoteSuccessNeedsReview(
                        $subscriptionId,
                        $runtimeContext,
                        (string) ($outcome['response_code'] ?? ''),
                        (string) ($outcome['reason'] ?? '')
                    );
                    $contextStore->markProcessed($subscriptionId, $context);
                    $this->persistRenewedStoredCredential($subscription, $outcome['result'] ?? null, $runtimeContext);

                    return;
                }

                if (($outcome['outcome'] ?? '') === 'success') {
                    $result = $outcome['result'] ?? null;
                    if ($result instanceof RedsysMitRenewalResult) {
                        $attemptLedger->markSuccessful($subscriptionId, $runtimeContext, $result->responseCode());
                    }
                    $contextStore->markProcessed($subscriptionId, $context);
                    $this->persistRenewedStoredCredential($subscription, $result, $runtimeContext);
                    $this->scheduleSubscriptionRenewal($subscription);
                }
            });
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'Redsys MIT renewal attempt is already locked.') {
                throw $exception;
            }

            $this->maybeAddLog(
                $subscription,
                'Redsys MIT renewal skipped.',
                'This renewal attempt is already locked.',
                'warning'
            );
        }
    }

    private function isRecurringEnabled(): bool
    {
        $settings = $this->settings ?? new RedsysSettings();

        return $settings->get('enable_recurring') === 'yes';
    }

    private function renewalProcessor(): RedsysSubscriptionRenewalProcessor
    {
        $processor = apply_filters('fchub_redsys/subscription_renewal_processor', null);

        return $processor instanceof RedsysSubscriptionRenewalProcessor
            ? $processor
            : new RedsysSubscriptionRenewalProcessor();
    }

    private function scheduleSubscriptionRenewal(
        Subscription $subscription,
        ?RedsysSubscriptionRenewalScheduler $scheduler = null
    ): void {
        if (
            !$this->isRecurringEnabled()
            || !$this->isRedsysSubscription($subscription)
            || !$this->isGatewayManagedSubscription($subscription)
            || !$this->isActiveRenewableSubscription($subscription)
        ) {
            return;
        }

        $latestTransaction = $this->resolveLatestTransaction($subscription);
        $context = $this->buildStoredRenewalContext($subscription, $latestTransaction);
        if ($context === null) {
            return;
        }

        $this->persistInitialStoredCredential($subscription, $context, $latestTransaction);

        $credential = $this->resolveStoredCredential($subscription, $context, $latestTransaction);
        if ($credential === null || $credential->cofTransactionId() === null) {
            return;
        }

        $this->syncVendorReference($subscription);

        ($scheduler ?? new RedsysSubscriptionRenewalScheduler())->schedule(
            ObjectAccess::getString($subscription, 'id'),
            $context,
            $this->resolveNextRenewalTimestamp($subscription)
        );
    }

    private function buildStoredRenewalContext(
        Subscription $subscription,
        ?object $latestTransaction = null
    ): ?RedsysMitRenewalContext {
        $subscriptionId = ObjectAccess::getString($subscription, 'id');
        $subscriptionReference = $this->resolveSubscriptionReference($subscription);
        $amount = method_exists($subscription, 'getCurrentRenewalAmount')
            ? (int) $subscription->getCurrentRenewalAmount()
            : ObjectAccess::getInt($subscription, 'recurring_total');

        if ($amount <= 0) {
            $amount = ObjectAccess::getInt($subscription, 'recurring_total');
        }

        if ($amount <= 0) {
            $amount = ObjectAccess::getInt($subscription, 'recurring_amount');
        }

        if ($subscriptionId === '' || $subscriptionReference === '' || $amount <= 0) {
            return null;
        }

        $latestTransaction ??= $this->resolveLatestTransaction($subscription);
        $transactionMeta = is_object($latestTransaction) ? ObjectAccess::getArray($latestTransaction, 'meta') : [];
        $order = ObjectAccess::get($subscription, 'order');
        $orderConfig = is_object($order) ? ObjectAccess::getArray($order, 'config') : [];
        $settings = $this->settings ?? new RedsysSettings();
        $mode = $this->firstNonEmpty([
            (string) ($transactionMeta[Constants::META_PAYMENT_MODE] ?? ''),
            (string) ($orderConfig[Constants::CONFIG_PAYMENT_MODE] ?? ''),
            is_object($order) ? ObjectAccess::getString($order, 'mode') : '',
            $settings->getMode(),
        ]);
        $mode = $settings->normalizeMode($mode);
        $merchantCode = $this->firstNonEmpty([
            (string) ($transactionMeta[Constants::META_MERCHANT_CODE] ?? ''),
            (string) ($orderConfig[Constants::CONFIG_MERCHANT_CODE] ?? ''),
            $settings->getMerchantCodeForMode($mode),
        ]);
        $terminal = $this->firstNonEmpty([
            (string) ($transactionMeta[Constants::META_TERMINAL] ?? ''),
            (string) ($orderConfig[Constants::CONFIG_TERMINAL] ?? ''),
            $settings->getTerminalForMode($mode),
        ]);
        $signatureKey = $settings->getSignatureKeyForMode($mode);
        if ($merchantCode === '' || $terminal === '' || $signatureKey === '') {
            return null;
        }
        $currency = $this->firstNonEmpty([
            ObjectAccess::getString($subscription, 'currency'),
            is_object($order) ? ObjectAccess::getString($order, 'currency') : '',
            'EUR',
        ]);
        $nextBillingDate = ObjectAccess::getString($subscription, 'next_billing_date');
        $attempt = $this->resolveNextAttempt($subscription);

        if ($nextBillingDate === '') {
            return null;
        }

        return new RedsysMitRenewalContext(
            $subscriptionReference,
            RedsysOrderReference::fromTransaction(
                $subscriptionReference . '|' . $subscriptionId . '|' . $attempt . '|' . $nextBillingDate,
                $subscriptionId
            ),
            $amount,
            $currency,
            'Subscription renewal ' . $subscriptionReference,
            $attempt,
            $mode,
            $merchantCode,
            $terminal,
            null,
            hash('sha256', $signatureKey)
        );
    }

    private function withRuntimeSignature(RedsysMitRenewalContext $context): RedsysMitRenewalContext
    {
        $settings = $this->settings ?? new RedsysSettings();
        $mode = $settings->normalizeMode($context->mode() ?? $settings->getMode());
        $currentSignatureKey = $settings->getSignatureKeyForMode($mode);
        $currentSignatureFingerprint = hash('sha256', $currentSignatureKey);
        $storedFingerprint = $context->signatureKeyFingerprint();

        if (
            $storedFingerprint === null
            && (
                ($context->merchantCode() !== null && !$this->sameNumericIdentifier($context->merchantCode(), $settings->getMerchantCodeForMode($mode)))
                || ($context->terminal() !== null && !$this->sameNumericIdentifier($context->terminal(), $settings->getTerminalForMode($mode)))
            )
        ) {
            throw new \InvalidArgumentException(
                'Stored Redsys MIT renewal context is incomplete. Missing the original signature key fingerprint.'
            );
        }

        if ($storedFingerprint !== null && !hash_equals($storedFingerprint, $currentSignatureFingerprint)) {
            throw new \InvalidArgumentException(
                'Stored Redsys MIT renewal context signature key no longer matches the current gateway configuration.'
            );
        }

        return new RedsysMitRenewalContext(
            $context->subscriptionReference,
            $context->orderReference,
            $context->amount,
            $context->currency,
            $context->description,
            $context->attempt,
            $mode,
            $context->merchantCode() ?? $settings->getMerchantCodeForMode($mode),
            $context->terminal() ?? $settings->getTerminalForMode($mode),
            $currentSignatureKey
        );
    }

    private function resolveStoredCredential(
        Subscription $subscription,
        RedsysMitRenewalContext $context,
        ?object $latestTransaction = null
    ): ?RedsysStoredCredential {
        $binding = $this->storedCredentialBinding($subscription, $context);
        $candidate = $subscription->getMeta(Constants::META_STORED_CREDENTIAL, null);

        if (is_array($candidate)) {
            try {
                return RedsysStoredCredential::fromProtectedArrayForBinding($candidate, $binding);
            } catch (\Throwable) {
                // Fall through and try the latest transaction owned by this subscription.
            }
        }

        $transactionCredential = $this->resolveLatestTransactionMetaValue(
            $subscription,
            Constants::META_STORED_CREDENTIAL,
            $latestTransaction
        );
        if (is_array($transactionCredential)) {
            try {
                $credential = RedsysStoredCredential::fromArray($transactionCredential);
                $subscription->updateMeta(Constants::META_STORED_CREDENTIAL, $credential->toArrayForBinding($binding));

                return $credential;
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    private function persistInitialStoredCredential(
        Subscription $subscription,
        RedsysMitRenewalContext $context,
        ?object $latestTransaction = null
    ): void {
        $binding = $this->storedCredentialBinding($subscription, $context);
        $existingCredential = $subscription->getMeta(Constants::META_STORED_CREDENTIAL, null);
        if (is_array($existingCredential)) {
            try {
                RedsysStoredCredential::fromProtectedArrayForBinding($existingCredential, $binding);
                return;
            } catch (\Throwable) {
                // Fall through and try to recover from the latest successful transaction.
            }
        }

        $storedCredential = $this->resolveLatestTransactionMetaValue(
            $subscription,
            Constants::META_STORED_CREDENTIAL,
            $latestTransaction
        );
        if (is_array($storedCredential)) {
            try {
                $credential = RedsysStoredCredential::fromArray($storedCredential);
                $subscription->updateMeta(
                    Constants::META_STORED_CREDENTIAL,
                    $credential->toArrayForBinding($binding)
                );
            } catch (\Throwable) {
                // Leave the subscription without a renewal credential instead of copying malformed data.
            }
        }
    }

    private function persistRenewedStoredCredential(
        Subscription $subscription,
        mixed $result,
        RedsysMitRenewalContext $context
    ): void {
        if (!$result instanceof RedsysMitRenewalResult) {
            return;
        }

        $subscription->updateMeta(
            Constants::META_STORED_CREDENTIAL,
            $result->storedCredential()->toArrayForBinding($this->storedCredentialBinding($subscription, $context))
        );
    }

    private function resolveLatestTransactionMetaValue(
        Subscription $subscription,
        string $key,
        ?object $latestTransaction = null
    ): mixed {
        $transaction = $latestTransaction ?? $this->resolveLatestTransaction($subscription);
        if (!is_object($transaction)) {
            return null;
        }

        return ObjectAccess::getArray($transaction, 'meta')[$key] ?? null;
    }

    private function resolveLatestTransaction(Subscription $subscription): ?object
    {
        $transaction = $subscription->getLatestTransaction();

        return is_object($transaction) ? $transaction : null;
    }

    private function resolveNextRenewalTimestamp(Subscription $subscription): int
    {
        $nextBillingDate = ObjectAccess::getString($subscription, 'next_billing_date');
        $timestamp = $nextBillingDate !== '' ? strtotime($nextBillingDate) : false;

        if (!is_int($timestamp) || $timestamp <= time()) {
            return time() + 60;
        }

        return $timestamp;
    }

    private function resolveNextAttempt(Subscription $subscription): int
    {
        if ($this->readMeta($subscription, 'redsys_renewal_last_outcome') !== 'retry') {
            return 1;
        }

        return max(1, (int) $subscription->getMeta('redsys_renewal_next_attempt', 1));
    }

    private function findSubscription(int|string $subscriptionId): ?Subscription
    {
        if (!class_exists(Subscription::class)) {
            return null;
        }

        $subscription = Subscription::query()->where('id', $subscriptionId)->first();

        return $subscription instanceof Subscription ? $subscription : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveEventSubscription(array $data): ?Subscription
    {
        $subscription = $data['subscription'] ?? null;

        return $subscription instanceof Subscription ? $subscription : null;
    }

    private function isRedsysSubscription(Subscription $subscription): bool
    {
        return ObjectAccess::getString($subscription, 'current_payment_method') === Constants::GATEWAY_SLUG;
    }

    /**
     * Store-managed ('system') renewals are charged by FluentCart's SystemChargeService via chargeRenewal(),
     * and 'manual' subscriptions are invoiced without auto-charging. Never dual-schedule either here.
     */
    private function isGatewayManagedSubscription(Subscription $subscription): bool
    {
        $collectionMethod = strtolower(ObjectAccess::getString($subscription, 'collection_method'));

        return !in_array($collectionMethod, ['system', 'manual'], true);
    }

    private function isRenewableSubscriptionStatus(Subscription $subscription): bool
    {
        if (method_exists($subscription, 'isCancelScheduled') && $subscription->isCancelScheduled()) {
            return false;
        }

        return in_array(
            ObjectAccess::getString($subscription, 'status'),
            [
                Status::SUBSCRIPTION_ACTIVE,
                Status::SUBSCRIPTION_TRIALING,
                Status::SUBSCRIPTION_FAILING,
                'past_due',
            ],
            true
        );
    }

    private function canProcessRenewalInStoreMode(?string $mode): bool
    {
        if ($mode === null || $mode === '') {
            return true;
        }

        $helperClass = 'FluentCart\\App\\Services\\Payments\\SubscriptionHelper';
        $checker = [$helperClass, 'canProcessInMode'];
        if (class_exists($helperClass) && is_callable($checker)) {
            return (bool) $checker($mode);
        }

        return true;
    }

    private function rearmModeHeldRenewal(int|string $subscriptionId, RedsysMitRenewalContext $context): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }

        $normalizedId = trim((string) $subscriptionId);
        if ($normalizedId === '') {
            return;
        }

        as_schedule_single_action(
            time() + 86400,
            RedsysSubscriptionRenewalScheduler::ACTION_HOOK,
            [
                'subscription_id' => $normalizedId,
                'attempt' => $context->attempt,
                'context_id' => $context->fingerprint(),
            ],
            RedsysSubscriptionRenewalScheduler::ACTION_GROUP,
            false
        );
    }

    private function isActiveRenewableSubscription(Subscription $subscription): bool
    {
        return in_array(
            ObjectAccess::getString($subscription, 'status'),
            ['active', 'trialing'],
            true
        );
    }

    /**
     * @param list<string> $values
     */
    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $value) {
            $value = trim($value);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function sameNumericIdentifier(string $left, string $right): bool
    {
        $left = trim($left);
        $right = trim($right);

        if (
            $left === ''
            || $right === ''
            || preg_match('/^\d+$/', $left) !== 1
            || preg_match('/^\d+$/', $right) !== 1
        ) {
            return false;
        }

        return $this->normalizeNumericIdentifier($left) === $this->normalizeNumericIdentifier($right);
    }

    private function normalizeNumericIdentifier(string $value): string
    {
        $normalized = ltrim(trim($value), '0');

        return $normalized === '' ? '0' : $normalized;
    }

    /**
     * @return array<string, string>
     */
    private function storedCredentialBinding(Subscription $subscription, RedsysMitRenewalContext $context): array
    {
        return array_filter([
            'scope' => 'subscription',
            'subscription_id' => ObjectAccess::getString($subscription, 'id'),
            'subscription_reference' => $context->subscriptionReference,
            'mode' => $context->mode() ?? '',
            'merchant_code' => $context->merchantCode() ?? '',
            'terminal' => $context->terminal() ?? '',
            'signature_key_fingerprint' => $context->signatureKeyFingerprint() ?? '',
        ], static fn (string $value): bool => $value !== '');
    }

    private function syncVendorReference(Subscription $subscriptionModel): void
    {
        if ($this->readString($subscriptionModel, 'vendor_subscription_id') !== '') {
            return;
        }

        $reference = $this->resolveSubscriptionReference($subscriptionModel);
        if ($reference === '') {
            return;
        }

        $subscriptionModel->vendor_subscription_id = $reference;
        $subscriptionModel->save();
    }

    private function maybeAddLog(object $subscription, string $title, string $description, string $type): void
    {
        if (method_exists($subscription, 'addLog')) {
            $subscription->addLog($title, $description, $type);
        }
    }

    private function resolveSubscriptionReference(Subscription $subscriptionModel): string
    {
        $directReference = $this->readString($subscriptionModel, 'subscription_reference');
        if ($directReference !== '') {
            return $directReference;
        }

        $config = $this->readArray($subscriptionModel, 'config');

        $configReference = trim((string) ($config['redsys_subscription_reference'] ?? ''));
        if ($configReference !== '') {
            return $configReference;
        }

        $configIntent = $config['redsys_subscription_intent'] ?? null;
        $intentReference = is_array($configIntent)
            ? trim((string) ($configIntent['redsys_subscription_reference'] ?? ''))
            : '';
        if ($intentReference !== '') {
            return $intentReference;
        }

        $metaReference = $this->readMeta($subscriptionModel, 'redsys_subscription_reference');
        if ($metaReference !== '') {
            return $metaReference;
        }

        $intent = $subscriptionModel->getMeta('redsys_subscription_intent', []);
        if (is_array($intent)) {
            $metaIntentReference = trim((string) ($intent['redsys_subscription_reference'] ?? ''));
            if ($metaIntentReference !== '') {
                return $metaIntentReference;
            }
        }

        $vendorReference = $this->readString($subscriptionModel, 'vendor_subscription_id');
        if ($vendorReference !== '') {
            return $vendorReference;
        }

        return $this->readString($subscriptionModel, 'uuid');
    }

    private function readMeta(Subscription $subscriptionModel, string $key): string
    {
        return trim((string) $subscriptionModel->getMeta($key, ''));
    }

    /**
     * @return array<string, mixed>
     */
    private function readArray(object $subject, string $field): array
    {
        $value = $subject->{$field} ?? [];

        return is_array($value) ? $value : [];
    }

    private function readString(object $subject, string $field): string
    {
        return trim((string) ($subject->{$field} ?? ''));
    }
}
