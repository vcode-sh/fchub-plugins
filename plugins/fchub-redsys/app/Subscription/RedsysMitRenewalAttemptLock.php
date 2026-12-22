<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Support\RedsysAdvisoryLock;

final class RedsysMitRenewalAttemptLock
{
    private const OPTION_PREFIX = 'fchub_redsys_mit_attempt_lock_';
    private const LOCK_NAMESPACE = 'mit';

    /** @var array<string, string> */
    private array $tokens = [];

    public function __construct(
        private readonly int $ttl = 900
    ) {
        if ($this->ttl <= 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal attempt lock TTL must be positive.');
        }
    }

    public function acquire(int|string $subscriptionId, int $attempt): bool
    {
        $identity = $this->attemptIdentity($subscriptionId, $attempt);
        $lockName = $this->lockName($identity);
        $optionName = $this->optionName($identity);
        $token = RedsysAdvisoryLock::acquire($lockName, $optionName, $this->ttl);

        if ($token === null) {
            return false;
        }

        $this->tokens[$optionName] = $token;

        return true;
    }

    public function release(int|string $subscriptionId, int $attempt): void
    {
        $identity = $this->attemptIdentity($subscriptionId, $attempt);
        $lockName = $this->lockName($identity);
        $optionName = $this->optionName($identity);
        $token = $this->tokens[$optionName] ?? null;

        if ($token !== null) {
            RedsysAdvisoryLock::release($lockName, $optionName, $token);
        }

        unset($this->tokens[$optionName]);
    }

    public function isLocked(int|string $subscriptionId, int $attempt): bool
    {
        $identity = $this->attemptIdentity($subscriptionId, $attempt);

        return RedsysAdvisoryLock::isLocked($this->lockName($identity), $this->optionName($identity));
    }

    public function run(int|string $subscriptionId, int $attempt, callable $callback): mixed
    {
        if (!$this->acquire($subscriptionId, $attempt)) {
            throw new \RuntimeException('Redsys MIT renewal attempt is already locked.');
        }

        try {
            return $callback();
        } finally {
            $this->release($subscriptionId, $attempt);
        }
    }

    private function attemptIdentity(int|string $subscriptionId, int $attempt): string
    {
        if ($attempt <= 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal attempt must be positive.');
        }

        return $this->normalizeSubscriptionId($subscriptionId) . '|' . $attempt;
    }

    private function lockName(string $identity): string
    {
        return RedsysAdvisoryLock::buildLockName(self::LOCK_NAMESPACE, $identity);
    }

    private function optionName(string $identity): string
    {
        return self::OPTION_PREFIX . hash('sha256', $identity);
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
