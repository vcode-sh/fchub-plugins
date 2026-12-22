<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

final class RedsysSubscriptionRenewalScheduler
{
    public const ACTION_HOOK = 'fchub_redsys/subscription_renewal';
    public const ACTION_GROUP = 'fchub-redsys-subscription-renewals';

    private readonly RedsysSubscriptionRenewalContextStore $contextStore;

    public function __construct(
        ?RedsysSubscriptionRenewalContextStore $contextStore = null,
        private readonly string $actionHook = self::ACTION_HOOK,
        private readonly string $actionGroup = self::ACTION_GROUP
    ) {
        $this->contextStore = $contextStore ?? new RedsysSubscriptionRenewalContextStore();
    }

    public function schedule(int|string $subscriptionId, RedsysMitRenewalContext $context, int $runAt): bool
    {
        $normalizedSubscriptionId = $this->normalizeSubscriptionId($subscriptionId);

        $this->assertScheduleTimestamp($runAt);
        $this->assertActionSchedulerAvailable();

        if ($this->hasScheduledAction($this->actionArgs($normalizedSubscriptionId, $context))) {
            return false;
        }

        $previousContext = $this->contextStore->get($normalizedSubscriptionId);
        if ($previousContext !== null && $previousContext->fingerprint() !== $context->fingerprint()) {
            $this->unscheduleAction($normalizedSubscriptionId, $previousContext);
        }

        $this->contextStore->persist($normalizedSubscriptionId, $context);

        return $this->scheduleAttempt($normalizedSubscriptionId, $context, $runAt);
    }

    public function rescheduleRecoverableFailure(int|string $subscriptionId, int $currentAttempt, int $runAt): bool
    {
        if ($currentAttempt <= 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal attempt must be positive.');
        }

        $normalizedSubscriptionId = $this->normalizeSubscriptionId($subscriptionId);

        $this->assertScheduleTimestamp($runAt);
        $this->assertActionSchedulerAvailable();

        $storedContext = $this->contextStore->get($normalizedSubscriptionId);
        if ($storedContext === null) {
            throw new \RuntimeException('Redsys renewal context is not stored for subscription.');
        }

        $nextAttempt = $currentAttempt + 1;

        if ($storedContext->attempt < $nextAttempt) {
            $storedContext = $storedContext->withAttempt($nextAttempt);
            $this->contextStore->persist($normalizedSubscriptionId, $storedContext);
        } elseif ($storedContext->attempt > $nextAttempt) {
            return false;
        }

        return $this->scheduleAttempt($normalizedSubscriptionId, $storedContext, $runAt);
    }

    public function getContext(
        int|string $subscriptionId,
        ?int $attempt = null,
        ?string $contextId = null
    ): ?RedsysMitRenewalContext {
        return $this->contextStore->get($subscriptionId, $attempt, $contextId);
    }

    public function unschedule(int|string $subscriptionId): void
    {
        $normalizedSubscriptionId = $this->normalizeSubscriptionId($subscriptionId);
        $storedContext = $this->contextStore->get($normalizedSubscriptionId);

        if ($storedContext !== null) {
            $this->unscheduleAction($normalizedSubscriptionId, $storedContext);
        }

        $this->contextStore->delete($normalizedSubscriptionId);
    }

    private function unscheduleAction(string $subscriptionId, RedsysMitRenewalContext $context): void
    {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action($this->actionHook, $this->actionArgs($subscriptionId, $context), $this->actionGroup);
        }
    }

    private function scheduleAttempt(string $subscriptionId, RedsysMitRenewalContext $context, int $runAt): bool
    {
        $args = $this->actionArgs($subscriptionId, $context);

        if ($this->hasScheduledAction($args)) {
            return false;
        }

        $actionId = as_schedule_single_action($runAt, $this->actionHook, $args, $this->actionGroup, false);

        return $actionId > 0;
    }

    /**
     * @param array{subscription_id: string, attempt: int, context_id: string} $args
     */
    private function hasScheduledAction(array $args): bool
    {
        if (function_exists('as_has_scheduled_action')) {
            return as_has_scheduled_action($this->actionHook, $args, $this->actionGroup) !== false;
        }

        if (function_exists('as_next_scheduled_action')) {
            return as_next_scheduled_action($this->actionHook, $args, $this->actionGroup) !== false;
        }

        return false;
    }

    private function assertActionSchedulerAvailable(): void
    {
        if (!function_exists('as_schedule_single_action')) {
            throw new \RuntimeException('Action Scheduler is required to schedule Redsys subscription renewals.');
        }
    }

    private function assertScheduleTimestamp(int $runAt): void
    {
        if ($runAt <= 0) {
            throw new \InvalidArgumentException('Redsys renewal schedule timestamp must be positive.');
        }
    }

    /**
     * @return array{subscription_id: string, attempt: int, context_id: string}
     */
    private function actionArgs(string $subscriptionId, RedsysMitRenewalContext $context): array
    {
        return [
            'subscription_id' => $subscriptionId,
            'attempt' => $context->attempt,
            'context_id' => $context->fingerprint(),
        ];
    }

    private function normalizeSubscriptionId(int|string $subscriptionId): string
    {
        $normalized = trim((string) $subscriptionId);

        if ($normalized === '') {
            throw new \InvalidArgumentException('Redsys subscription id is required.');
        }

        return $normalized;
    }
}
