<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

final readonly class RetryPlanner
{
    /**
     * @param array<string, mixed> $schedule
     */
    public function nextRetryAt(array $schedule, \DateTimeImmutable $now): ?string
    {
        $days = $this->retryDays($schedule);
        if ($days === []) {
            return null;
        }

        $attemptCount = max(0, (int) ($schedule['attempt_count'] ?? 0));
        if ($attemptCount >= count($days)) {
            return null;
        }

        $next = $now->modify('+' . $days[$attemptCount] . ' days');

        return $next->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $schedule
     * @return list<int>
     */
    private function retryDays(array $schedule): array
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $snapshot = is_array($config['checkout_snapshot'] ?? null) ? $config['checkout_snapshot'] : [];
        $profile = is_array($snapshot['product_profile'] ?? null) ? $snapshot['product_profile'] : [];
        $raw = $snapshot['retry_days_after_failure'] ?? $profile['retry_days_after_failure'] ?? [1, 3, 7];

        if (! is_array($raw)) {
            return [];
        }

        $days = [];
        foreach ($raw as $day) {
            if (is_numeric($day) && (int) $day > 0) {
                $days[] = (int) $day;
            }
        }

        return array_values(array_unique($days));
    }
}
