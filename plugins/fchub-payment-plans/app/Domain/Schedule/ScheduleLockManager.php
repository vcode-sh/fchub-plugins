<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Storage\ScheduleRepository;

final class ScheduleLockManager
{
    private const DEFAULT_TTL_SECONDS = 900;

    /** @var array<string, int> Re-entrancy depth per active scoped lock key. */
    private static array $activeScopedDepth = [];

    public function __construct(private readonly ScheduleRepository $schedules)
    {
    }

    /**
     * Executes $callback under a per-schedule DB lock, supporting safe in-process re-entrancy
     * when an outer locked service invokes an inner locked service on the same schedule.
     *
     * @template T
     * @param callable(): T $callback
     * @param callable(): T $onLocked
     * @return T
     */
    public function withLock(
        int $scheduleId,
        callable $callback,
        callable $onLocked,
        ?\DateTimeImmutable $now = null,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): mixed {
        if ($scheduleId <= 0) {
            return $onLocked();
        }

        $scopeKey = $this->schedules->table() . ':' . $scheduleId;
        if ((self::$activeScopedDepth[$scopeKey] ?? 0) > 0) {
            self::$activeScopedDepth[$scopeKey]++;

            try {
                return $callback();
            } finally {
                self::$activeScopedDepth[$scopeKey]--;
            }
        }

        $token = $this->acquire(['id' => $scheduleId], $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $ttlSeconds);
        if ($token === null) {
            return $onLocked();
        }

        self::$activeScopedDepth[$scopeKey] = 1;

        try {
            return $callback();
        } finally {
            unset(self::$activeScopedDepth[$scopeKey]);
            $this->release($scheduleId, $token);
        }
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function acquire(array $schedule, \DateTimeImmutable $now, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): ?string
    {
        $id = (int) ($schedule['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }

        $token = $this->token($id, $now);
        $nowGmt = $this->format($now);
        $staleBefore = $this->format($now->modify('-' . max(1, $ttlSeconds) . ' seconds'));

        return $this->schedules->acquireLock($id, $token, $nowGmt, $staleBefore) ? $token : null;
    }

    public function release(int $scheduleId, string $token): void
    {
        if ($scheduleId > 0 && $token !== '') {
            $this->schedules->releaseLock($scheduleId, $token);
        }
    }

    private function token(int $scheduleId, \DateTimeImmutable $now): string
    {
        return hash('sha256', $scheduleId . '|' . $now->format('U.u') . '|' . bin2hex(random_bytes(8)));
    }

    private function format(\DateTimeImmutable $date): string
    {
        return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
