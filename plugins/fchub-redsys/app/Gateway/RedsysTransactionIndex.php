<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\RedsysAdvisoryLock;

final class RedsysTransactionIndex
{
    private const OPTION_NAME = 'fchub_redsys_transaction_index';
    private const LOCK_NAMESPACE = 'idx';
    private const LOCK_OPTION_NAME = 'fchub_redsys_transaction_index_lock';

    private const LEGACY_OPTION_PREFIX = 'fchub_redsys_transaction_index_';

    private const DEFAULT_MAX_ENTRIES = 500;

    private const DEFAULT_TTL_SECONDS = 7776000; // 90 days

    public function __construct(
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly int $ttlSeconds = self::DEFAULT_TTL_SECONDS
    ) {
        if ($this->maxEntries <= 0) {
            throw new \InvalidArgumentException('Redsys transaction index max entries must be positive.');
        }

        if ($this->ttlSeconds <= 0) {
            throw new \InvalidArgumentException('Redsys transaction index TTL must be positive.');
        }
    }

    public function remember(string $orderReference, string $transactionUuid): void
    {
        $orderReference = $this->normalizeOrderReference($orderReference);
        $transactionUuid = sanitize_text_field(trim($transactionUuid));

        if ($orderReference === '' || $transactionUuid === '') {
            return;
        }

        $lockName = RedsysAdvisoryLock::buildLockName(self::LOCK_NAMESPACE, self::OPTION_NAME);

        RedsysAdvisoryLock::withLock($lockName, self::LOCK_OPTION_NAME, 15, 2, function () use (
            $orderReference,
            $transactionUuid
        ): void {
            $now = time();
            $entries = $this->pruneEntries($this->readEntries(), $now);
            unset($entries[$orderReference]);
            $entries[$orderReference] = [
                'transaction_uuid' => $transactionUuid,
                'indexed_at' => $now,
            ];

            if (count($entries) > $this->maxEntries) {
                $entries = array_slice($entries, -$this->maxEntries, null, true);
            }

            update_option(self::OPTION_NAME, $entries, false);
        });
    }

    public function findTransactionUuid(string $orderReference): string
    {
        $orderReference = $this->normalizeOrderReference($orderReference);
        if ($orderReference === '') {
            return '';
        }

        $entries = $this->readEntries();
        $entry = $entries[$orderReference] ?? null;
        if (is_array($entry) && !$this->isExpired($entry, time())) {
            $uuid = sanitize_text_field(trim((string) ($entry['transaction_uuid'] ?? '')));
            if ($uuid !== '') {
                return $uuid;
            }
        }

        $legacy = get_option($this->legacyOptionName($orderReference), null);
        if (!is_array($legacy)) {
            return '';
        }

        return sanitize_text_field(trim((string) ($legacy['transaction_uuid'] ?? '')));
    }

    /**
     * @return array<string, array{transaction_uuid: string, indexed_at: int}>
     */
    private function readEntries(): array
    {
        $stored = get_option(self::OPTION_NAME, null);
        if (!is_array($stored)) {
            return [];
        }

        $entries = [];
        foreach ($stored as $reference => $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $normalizedRef = $this->normalizeOrderReference((string) $reference);
            $uuid = sanitize_text_field(trim((string) ($entry['transaction_uuid'] ?? '')));
            $indexedAt = (int) ($entry['indexed_at'] ?? 0);

            if ($normalizedRef === '' || $uuid === '') {
                continue;
            }

            $entries[$normalizedRef] = [
                'transaction_uuid' => $uuid,
                'indexed_at' => $indexedAt,
            ];
        }

        return $entries;
    }

    /**
     * @param array<string, array{transaction_uuid: string, indexed_at: int}> $entries
     * @return array<string, array{transaction_uuid: string, indexed_at: int}>
     */
    private function pruneEntries(array $entries, int $now): array
    {
        return array_filter(
            $entries,
            fn (array $entry): bool => !$this->isExpired($entry, $now)
        );
    }

    /**
     * @param array{transaction_uuid?: string, indexed_at?: int} $entry
     */
    private function isExpired(array $entry, int $now): bool
    {
        $indexedAt = (int) ($entry['indexed_at'] ?? 0);

        return $indexedAt > 0 && ($now - $indexedAt) > $this->ttlSeconds;
    }

    private function legacyOptionName(string $orderReference): string
    {
        return self::LEGACY_OPTION_PREFIX . hash('sha256', $orderReference);
    }

    private function normalizeOrderReference(string $orderReference): string
    {
        return strtoupper(sanitize_text_field(trim($orderReference)));
    }
}
