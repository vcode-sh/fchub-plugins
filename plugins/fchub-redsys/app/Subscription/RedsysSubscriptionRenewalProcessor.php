<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use Closure;
use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Rest\RedsysRestResponseException;
use FChubRedsys\Rest\RedsysRestTransportException;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\RedsysResponseCodes;
use FluentCart\App\Models\Subscription;
use FluentCart\App\Modules\Subscriptions\Services\SubscriptionService;

final class RedsysSubscriptionRenewalProcessor
{
    public const MAX_RETRY_ATTEMPTS = 3;
    public const DEFAULT_RETRY_DELAY = 86400;

    /** @var Closure(RedsysMitRenewalContext, RedsysStoredCredential): RedsysMitRenewalResult */
    private readonly Closure $renew;

    /** @var Closure(array<string, mixed>, object, array<string, mixed>): mixed */
    private readonly Closure $recordRenewalPayment;

    /** @var Closure(object, array<string, mixed>): mixed */
    private readonly Closure $syncSubscriptionStates;

    public function __construct(
        ?callable $renew = null,
        ?callable $recordRenewalPayment = null,
        ?callable $syncSubscriptionStates = null
    ) {
        $renew ??= static fn (RedsysMitRenewalContext $context, RedsysStoredCredential $credential): RedsysMitRenewalResult
            => (new RedsysMitRenewalService())->renew($context, $credential);
        $recordRenewalPayment ??= static fn (array $transactionData, object $subscription, array $subscriptionUpdateData): mixed
            => SubscriptionService::recordRenewalPayment($transactionData, $subscription, $subscriptionUpdateData);
        $syncSubscriptionStates ??= static fn (object $subscription, array $subscriptionUpdateData): mixed
            => $subscription instanceof Subscription
                ? SubscriptionService::syncSubscriptionStates($subscription, $subscriptionUpdateData)
                : $subscription;

        $this->renew = $renew instanceof Closure ? $renew : Closure::fromCallable($renew);
        $this->recordRenewalPayment = $recordRenewalPayment instanceof Closure
            ? $recordRenewalPayment
            : Closure::fromCallable($recordRenewalPayment);
        $this->syncSubscriptionStates = $syncSubscriptionStates instanceof Closure
            ? $syncSubscriptionStates
            : Closure::fromCallable($syncSubscriptionStates);
    }

    /**
     * @return array<string, mixed>
     */
    public function process(
        object $subscription,
        RedsysMitRenewalContext $context,
        RedsysStoredCredential $credential,
        int $attempt = 1
    ): array {
        try {
            $renew = $this->renew;
            $result = $renew($context, $credential);
        } catch (RedsysRestTransportException | RedsysRestResponseException $exception) {
            return $this->buildUnknownNeedsReviewResult(
                $subscription,
                $context,
                $attempt,
                $this->safeReason($exception->getMessage())
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->buildTerminalFailureResult($subscription, $context, $attempt, $this->safeReason($exception->getMessage()));
        }

        if ($result->isSuccessful()) {
            try {
                return $this->buildSuccessResult($subscription, $context, $result, $attempt);
            } catch (\Throwable $exception) {
                return $this->buildRemoteSuccessNeedsReviewResult(
                    $subscription,
                    $context,
                    $result,
                    $attempt,
                    $this->safeReason($exception->getMessage())
                );
            }
        }

        if (
            RedsysResponseCodes::isRecoverableDecline($result->responseCode())
            && $attempt < self::MAX_RETRY_ATTEMPTS
        ) {
            return $this->buildRecoverableFailureResult(
                $subscription,
                $context,
                $attempt,
                sprintf(
                    'Redsys MIT renewal was temporarily declined with response code %1$s (%2$s).',
                    $result->responseCode(),
                    RedsysResponseCodes::describe($result->responseCode())
                ),
                $result->responseCode()
            );
        }

        return $this->buildTerminalFailureResult(
            $subscription,
            $context,
            $attempt,
            sprintf(
                'Redsys MIT renewal was rejected with response code %1$s (%2$s).',
                $result->responseCode(),
                RedsysResponseCodes::describe($result->responseCode())
            ),
            $result->responseCode()
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function expireAfterRetryExhaustion(
        object $subscription,
        RedsysMitRenewalContext $context,
        int $attempt,
        string $reason
    ): array {
        return $this->buildTerminalFailureResult($subscription, $context, $attempt, $this->safeReason($reason));
    }

    /**
     * @return array<string, mixed>
     */
    public function expireWithoutContext(object $subscription, int $attempt, string $reason): array
    {
        $reason = $this->safeReason($reason);
        $syncSubscriptionStates = $this->syncSubscriptionStates;
        $updatedSubscription = $syncSubscriptionStates($subscription, [
            'status' => 'expired',
            'meta' => [
                'redsys_renewal_last_attempt' => (string) $attempt,
                'redsys_renewal_next_attempt' => '1',
                'redsys_renewal_last_outcome' => 'terminal_failure',
                'redsys_renewal_last_error' => $reason,
            ],
        ]);

        $this->maybeAddLog(
            $subscription,
            'Redsys MIT renewal failed permanently.',
            $reason,
            'error'
        );

        return [
            'outcome' => 'terminal_failure',
            'subscription' => $updatedSubscription,
            'reason' => $reason,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSuccessResult(
        object $subscription,
        RedsysMitRenewalContext $context,
        RedsysMitRenewalResult $result,
        int $attempt
    ): array {
        $recordedAt = gmdate('Y-m-d H:i:s');
        $transactionData = [
            'subscription_id' => $subscription->id ?? null,
            'payment_method' => $subscription->current_payment_method ?? Constants::GATEWAY_SLUG,
            'currency' => strtoupper($context->currency),
            'vendor_charge_id' => $result->orderReference(),
            'total' => RedsysCurrencyMap::toInternalAmount($result->amount(), $context->currency),
            'created_at' => $recordedAt,
            'meta' => array_filter([
                'settled_at' => $recordedAt,
                Constants::META_ORDER_REFERENCE => $result->orderReference(),
                Constants::META_PAYMENT_MODE => $context->mode(),
                Constants::META_MERCHANT_CODE => $result->merchantCode(),
                Constants::META_TERMINAL => $result->terminal(),
                Constants::META_SIGNATURE_KEY_FINGERPRINT => $context->signatureKeyFingerprint(),
                Constants::META_RESPONSE_CODE => $result->responseCode(),
                Constants::META_AUTH_CODE => $result->authorisationCode(),
                Constants::META_STORED_CREDENTIAL => $result->storedCredential()->toArrayForBinding(
                    $this->storedCredentialBinding($subscription, $context)
                ),
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ];

        if ($context->mode() !== null) {
            $transactionData['payment_mode'] = $context->mode();
        }

        $subscriptionUpdateData = [
            'status' => 'active',
            'current_payment_method' => $transactionData['payment_method'],
            'meta' => [
                'redsys_renewal_last_attempt' => (string) $attempt,
                'redsys_renewal_next_attempt' => '1',
                'redsys_renewal_last_outcome' => 'success',
                'redsys_renewal_last_order_reference' => $result->orderReference(),
                'redsys_renewal_last_response_code' => $result->responseCode(),
            ],
        ];

        $nextBillingDate = $this->resolveNextBillingDate($subscription);
        if ($nextBillingDate !== null) {
            $subscriptionUpdateData['next_billing_date'] = $nextBillingDate;
        }

        $recordRenewalPayment = $this->recordRenewalPayment;
        $recordedTransaction = $recordRenewalPayment($transactionData, $subscription, $subscriptionUpdateData);

        if ($recordedTransaction instanceof \WP_Error) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Error message becomes internal review reason, not direct HTML output.
            throw new \RuntimeException($recordedTransaction->get_error_message() ?: 'FluentCart failed to record the renewal payment.');
        }

        $this->maybeAddLog(
            $subscription,
            'Redsys MIT renewal succeeded.',
            sprintf(
                'Recorded renewal payment for order reference %1$s with response code %2$s.',
                $result->orderReference(),
                $result->responseCode()
            ),
            'info'
        );

        return [
            'outcome' => 'success',
            'result' => $result,
            'recorded_transaction' => $recordedTransaction,
            'subscription' => $subscription,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildUnknownNeedsReviewResult(
        object $subscription,
        RedsysMitRenewalContext $context,
        int $attempt,
        string $reason
    ): array {
        $reason = $this->safeReason($reason);
        $syncSubscriptionStates = $this->syncSubscriptionStates;
        $updatedSubscription = $syncSubscriptionStates($subscription, [
            'status' => 'failing',
            'meta' => [
                'redsys_renewal_last_attempt' => (string) $attempt,
                'redsys_renewal_last_outcome' => 'unknown_needs_review',
                'redsys_renewal_last_error' => $reason,
                'redsys_renewal_last_order_reference' => $context->orderReference,
            ],
        ]);

        $this->maybeAddLog(
            $subscription,
            'Redsys MIT renewal outcome is unknown.',
            $reason . ' Review Redsys before retrying this renewal.',
            'error'
        );

        return [
            'outcome' => 'unknown_needs_review',
            'subscription' => $updatedSubscription,
            'reason' => $reason,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRemoteSuccessNeedsReviewResult(
        object $subscription,
        RedsysMitRenewalContext $context,
        RedsysMitRenewalResult $result,
        int $attempt,
        string $reason
    ): array {
        $syncSubscriptionStates = $this->syncSubscriptionStates;
        $updatedSubscription = $syncSubscriptionStates($subscription, [
            'status' => 'failing',
            'meta' => [
                'redsys_renewal_last_attempt' => (string) $attempt,
                'redsys_renewal_last_outcome' => 'remote_success_needs_review',
                'redsys_renewal_last_error' => $reason,
                'redsys_renewal_last_order_reference' => $result->orderReference(),
                'redsys_renewal_last_response_code' => $result->responseCode(),
            ],
        ]);

        $this->maybeAddLog(
            $subscription,
            'Redsys MIT renewal needs manual review.',
            sprintf(
                'Redsys authorised renewal %1$s, but FluentCart could not record the local payment: %2$s',
                $result->orderReference(),
                $reason
            ),
            'error'
        );

        return [
            'outcome' => 'remote_success_needs_review',
            'result' => $result,
            'subscription' => $updatedSubscription,
            'reason' => $reason,
            'response_code' => $result->responseCode(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRecoverableFailureResult(
        object $subscription,
        RedsysMitRenewalContext $context,
        int $attempt,
        string $reason,
        string $responseCode
    ): array {
        $reason = $this->safeReason($reason);
        $nextAttempt = $attempt + 1;
        $retryDelay = (int) apply_filters(
            'fchub_redsys/mit_renewal_retry_delay',
            self::DEFAULT_RETRY_DELAY,
            $attempt,
            $responseCode
        );
        $retryDelay = max(60, $retryDelay);

        $syncSubscriptionStates = $this->syncSubscriptionStates;
        $updatedSubscription = $syncSubscriptionStates($subscription, [
            'status' => 'failing',
            'meta' => [
                'redsys_renewal_last_attempt' => (string) $attempt,
                'redsys_renewal_next_attempt' => (string) $nextAttempt,
                'redsys_renewal_last_outcome' => 'retry',
                'redsys_renewal_last_error' => $reason,
                'redsys_renewal_last_order_reference' => $context->orderReference,
                'redsys_renewal_last_response_code' => $responseCode,
            ],
        ]);

        $this->maybeAddLog(
            $subscription,
            'Redsys MIT renewal will be retried.',
            $reason,
            'warning'
        );

        return [
            'outcome' => 'retry',
            'subscription' => $updatedSubscription,
            'reason' => $reason,
            'response_code' => $responseCode,
            'retry_delay' => $retryDelay,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTerminalFailureResult(
        object $subscription,
        RedsysMitRenewalContext $context,
        int $attempt,
        string $reason,
        ?string $responseCode = null
    ): array {
        $reason = $this->safeReason($reason);
        $syncSubscriptionStates = $this->syncSubscriptionStates;
        $updatedSubscription = $syncSubscriptionStates($subscription, [
            'status' => 'expired',
            'meta' => array_filter([
                'redsys_renewal_last_attempt' => (string) $attempt,
                'redsys_renewal_next_attempt' => '1',
                'redsys_renewal_last_outcome' => 'terminal_failure',
                'redsys_renewal_last_error' => $reason,
                'redsys_renewal_last_order_reference' => $context->orderReference,
                'redsys_renewal_last_response_code' => $responseCode,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ]);

        $this->maybeAddLog(
            $subscription,
            'Redsys MIT renewal failed permanently.',
            $reason,
            'error'
        );

        return [
            'outcome' => 'terminal_failure',
            'subscription' => $updatedSubscription,
            'reason' => $reason,
            'response_code' => $responseCode,
        ];
    }

    /**
     * Advance next_billing_date by one cycle from the renewal payment anchor.
     * Must NOT rely on Subscription::guessNextBillingDate(true) before recordRenewalPayment()
     * inserts the new renewal order, because FluentCart's guessNextBillingDate() queries
     * the previous paid order and would return the already-paid due date.
     */
    private function resolveNextBillingDate(object $subscription): ?string
    {
        $billingInterval = strtolower(trim((string) ($subscription->billing_interval ?? '')));
        $paidAt = time();
        $currentDueDate = trim((string) ($subscription->next_billing_date ?? ''));
        $currentDueTs = $currentDueDate !== '' ? strtotime($currentDueDate) : false;
        $anchorTs = (is_int($currentDueTs) && $paidAt <= $currentDueTs) ? $currentDueTs : $paidAt;

        if ($billingInterval !== '') {
            $helperClass = 'FluentCart\\App\\Services\\Payments\\SubscriptionHelper';
            $addInterval = [$helperClass, 'addBillingInterval'];
            if (class_exists($helperClass) && is_callable($addInterval)) {
                $schedule = null;
                $getSchedule = [$helperClass, 'getBillingSchedule'];
                if ($subscription instanceof Subscription && is_callable($getSchedule)) {
                    $schedule = $getSchedule($subscription);
                }

                $computed = $addInterval($anchorTs, $billingInterval, $schedule);
                if (is_int($computed) && $computed > $anchorTs) {
                    return gmdate('Y-m-d H:i:s', $computed);
                }
            }

            $advancedTs = $this->advanceBillingInterval($anchorTs, $billingInterval);
            if ($advancedTs !== null) {
                return gmdate('Y-m-d H:i:s', $advancedTs);
            }
        }

        if (!method_exists($subscription, 'guessNextBillingDate')) {
            return null;
        }

        $nextDate = trim((string) $subscription->guessNextBillingDate(true));

        return $nextDate !== '' ? $nextDate : null;
    }

    private function advanceBillingInterval(int $fromTs, string $interval): ?int
    {
        $monthsMap = [
            'monthly' => 1,
            'quarterly' => 3,
            'half_yearly' => 6,
            'yearly' => 12,
        ];

        if (isset($monthsMap[$interval])) {
            $hour = (int) gmdate('H', $fromTs);
            $min = (int) gmdate('i', $fromTs);
            $sec = (int) gmdate('s', $fromTs);
            $year = (int) gmdate('Y', $fromTs);
            $month = (int) gmdate('n', $fromTs) + $monthsMap[$interval];
            $firstOfTarget = gmmktime($hour, $min, $sec, $month, 1, $year);

            if ($firstOfTarget === false) {
                return null;
            }

            $day = min((int) gmdate('j', $fromTs), (int) gmdate('t', $firstOfTarget));
            $target = gmmktime($hour, $min, $sec, $month, $day, $year);

            return $target !== false ? $target : null;
        }

        if ($interval === 'daily') {
            return $fromTs + 86400;
        }

        if ($interval === 'weekly') {
            return $fromTs + (7 * 86400);
        }

        return null;
    }

    private function maybeAddLog(object $subscription, string $title, string $description, string $type): void
    {
        if (method_exists($subscription, 'addLog')) {
            $subscription->addLog($title, $description, $type);
        }
    }

    private function safeReason(string $reason): string
    {
        $reason = sanitize_text_field($reason);

        return strlen($reason) > 240 ? substr($reason, 0, 237) . '...' : $reason;
    }

    /**
     * @return array<string, string>
     */
    private function storedCredentialBinding(object $subscription, RedsysMitRenewalContext $context): array
    {
        return array_filter([
            'scope' => 'subscription',
            'subscription_id' => trim((string) ($subscription->id ?? '')),
            'subscription_reference' => $context->subscriptionReference,
            'mode' => $context->mode() ?? '',
            'merchant_code' => $context->merchantCode() ?? '',
            'terminal' => $context->terminal() ?? '',
            'signature_key_fingerprint' => $context->signatureKeyFingerprint() ?? '',
        ], static fn (string $value): bool => $value !== '');
    }
}
