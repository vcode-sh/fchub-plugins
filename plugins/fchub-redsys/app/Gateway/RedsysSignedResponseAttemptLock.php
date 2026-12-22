<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Support\RedsysAdvisoryLock;

final class RedsysSignedResponseAttemptLock
{
    private const OPTION_PREFIX = 'fchub_redsys_signed_response_lock_';
    private const LOCK_NAMESPACE = 'sr';

    /** @var array<string, string> */
    private array $tokens = [];

    public function __construct(
        private readonly int $ttl = 120
    ) {
        if ($this->ttl <= 0) {
            throw new \InvalidArgumentException('Redsys signed-response lock TTL must be positive.');
        }
    }

    public function acquire(object $transaction): bool
    {
        $identity = $this->transactionIdentity($transaction);
        $lockName = $this->lockName($identity);
        $optionName = $this->optionName($identity);
        $token = RedsysAdvisoryLock::acquire($lockName, $optionName, $this->ttl);

        if ($token === null) {
            return false;
        }

        $this->tokens[$optionName] = $token;

        return true;
    }

    public function release(object $transaction): void
    {
        $identity = $this->transactionIdentity($transaction);
        $lockName = $this->lockName($identity);
        $optionName = $this->optionName($identity);
        $token = $this->tokens[$optionName] ?? null;

        if ($token !== null) {
            RedsysAdvisoryLock::release($lockName, $optionName, $token);
        }

        unset($this->tokens[$optionName]);
    }

    public function isLocked(object $transaction): bool
    {
        $identity = $this->transactionIdentity($transaction);

        return RedsysAdvisoryLock::isLocked($this->lockName($identity), $this->optionName($identity));
    }

    private function lockName(string $identity): string
    {
        return RedsysAdvisoryLock::buildLockName(self::LOCK_NAMESPACE, $identity);
    }

    private function optionName(string $identity): string
    {
        return self::OPTION_PREFIX . hash('sha256', $identity);
    }

    private function transactionIdentity(object $transaction): string
    {
        $uuid = trim(ObjectAccess::getString($transaction, 'uuid'));
        if ($uuid !== '') {
            return 'uuid:' . $uuid;
        }

        $id = ObjectAccess::getInt($transaction, 'id');
        if ($id > 0) {
            return 'id:' . $id;
        }

        $chargeId = trim(ObjectAccess::getString($transaction, 'vendor_charge_id'));
        if ($chargeId !== '') {
            return 'charge:' . strtoupper($chargeId);
        }

        throw new \InvalidArgumentException('Redsys signed-response transaction identity is required.');
    }
}
