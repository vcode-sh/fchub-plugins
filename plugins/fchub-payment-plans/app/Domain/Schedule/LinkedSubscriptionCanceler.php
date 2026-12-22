<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

/**
 * Cancels a linked FluentCart subscription with an explicit tri-state outcome
 * so callers never mistake a gateway failure for a safe no-op.
 */
final readonly class LinkedSubscriptionCanceler
{
    public const ALREADY_INACTIVE = 'already_inactive';
    public const CANCELED = 'canceled';
    public const FAILED = 'failed';

    /**
     * @param array<string, mixed> $schedule
     * @return self::ALREADY_INACTIVE|self::CANCELED|self::FAILED
     */
    public function cancel(array $schedule, string $reason): string
    {
        $subscriptionId = (int) ($schedule['fluentcart_subscription_id'] ?? 0);
        if ($subscriptionId <= 0) {
            return self::ALREADY_INACTIVE;
        }

        if (! class_exists(\FluentCart\App\Models\Subscription::class)) {
            return self::FAILED;
        }

        try {
            $subscription = \FluentCart\App\Models\Subscription::find($subscriptionId);
            if (! $subscription instanceof \FluentCart\App\Models\Subscription) {
                return self::ALREADY_INACTIVE;
            }

            $status = strtolower(trim((string) $subscription->status));
            if (in_array($status, ['canceled', 'cancelled', 'completed', 'expired'], true)) {
                return self::ALREADY_INACTIVE;
            }

            $result = $subscription->cancelRemoteSubscription([
                'reason' => $reason,
                'fire_hooks' => false,
                'effective_from' => 'immediately',
            ]);

            $errorOutcome = $this->errorOutcome($result);
            if ($errorOutcome !== null) {
                return $errorOutcome;
            }

            if (is_array($result)) {
                $vendorErrorOutcome = $this->errorOutcome($result['vendor_result'] ?? null);
                if ($vendorErrorOutcome !== null) {
                    return $vendorErrorOutcome;
                }

                $returnedSub = $result['subscription'] ?? null;
                if (is_object($returnedSub) && isset($returnedSub->status)) {
                    $returnedStatus = strtolower(trim((string) $returnedSub->status));
                    if (in_array($returnedStatus, ['active', 'trialing'], true)) {
                        return self::FAILED;
                    }
                }
            }

            return self::CANCELED;
        } catch (\Throwable) {
            return self::FAILED;
        }
    }

    /**
     * @return self::ALREADY_INACTIVE|self::FAILED|null
     */
    private function errorOutcome(mixed $value): ?string
    {
        if (! is_wp_error($value)) {
            return null;
        }

        $code = strtolower(trim((string) $value->get_error_code()));
        if (in_array($code, ['subscription_already_cancelled', 'subscription_already_canceled'], true)) {
            return self::ALREADY_INACTIVE;
        }

        return self::FAILED;
    }
}
