<?php

declare(strict_types=1);

namespace FChubRedsys\Support;

/**
 * Prunes expired terminal ledger and processed-context rows from wp_options
 * using option_id cursor pagination so non-prunable rows never stall cleanup.
 */
final class RedsysOptionMaintenance
{
    public const DEFAULT_RETENTION_SECONDS = 7776000; // 90 days
    private const DEFAULT_BATCH_LIMIT = 200;
    private const DEFAULT_MAX_SCAN = 2000;

    private const REFUND_ATTEMPT_PREFIX = 'fchub_redsys_refund_attempt_';
    private const REFUND_LOCK_PREFIX = 'fchub_redsys_refund_attempt_lock_';
    private const MIT_ATTEMPT_PREFIX = 'fchub_redsys_mit_attempt_';
    private const MIT_LOCK_PREFIX = 'fchub_redsys_mit_attempt_lock_';
    private const PROCESSED_CONTEXT_PREFIX = 'fchub_redsys_subscription_renewal_context_processed_';

    public function pruneExpiredOptions(
        int $retentionSeconds = self::DEFAULT_RETENTION_SECONDS,
        int $batchLimit = self::DEFAULT_BATCH_LIMIT,
        int $maxScan = self::DEFAULT_MAX_SCAN
    ): int {
        if ($retentionSeconds <= 0 || $batchLimit <= 0 || $maxScan <= 0) {
            return 0;
        }

        $cutoff = time() - $retentionSeconds;
        $pageSize = min(self::DEFAULT_BATCH_LIMIT, $batchLimit, $maxScan);
        $lastOptionId = 0;
        $deleted = 0;
        $scanned = 0;

        while ($deleted < $batchLimit && $scanned < $maxScan) {
            $remainingScan = $maxScan - $scanned;
            $fetchLimit = min($pageSize, $remainingScan);
            $rows = $this->fetchCandidateRowsAfter($lastOptionId, $fetchLimit);

            if ($rows === []) {
                break;
            }

            $pageCount = count($rows);
            $maxOptionIdInPage = $lastOptionId;

            foreach ($rows as $row) {
                $scanned++;
                $optionId = $row['option_id'];
                if ($optionId > $maxOptionIdInPage) {
                    $maxOptionIdInPage = $optionId;
                }

                if ($this->isPrunable($row['option_name'], $row['option_value'], $cutoff)) {
                    if (delete_option($row['option_name'])) {
                        $deleted++;
                        if ($deleted >= $batchLimit) {
                            break;
                        }
                    }
                }

                if ($scanned >= $maxScan) {
                    break;
                }
            }

            if ($pageCount < $fetchLimit || $maxOptionIdInPage <= $lastOptionId) {
                break;
            }

            $lastOptionId = $maxOptionIdInPage;
        }

        return $deleted;
    }

    /**
     * @return list<array{option_id: int, option_name: string, option_value: mixed}>
     */
    private function fetchCandidateRowsAfter(int $afterOptionId, int $limit): array
    {
        $wpdb = $GLOBALS['wpdb'] ?? null;

        if (
            is_object($wpdb)
            && isset($wpdb->options)
            && is_string($wpdb->options)
            && method_exists($wpdb, 'prepare')
            && method_exists($wpdb, 'get_results')
        ) {
            $table = $wpdb->options;
            $sql = $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->options.
                "SELECT option_id, option_name, option_value FROM {$table}
                 WHERE option_id > %d
                   AND (
                       (option_name LIKE %s AND option_name NOT LIKE %s)
                       OR (option_name LIKE %s AND option_name NOT LIKE %s)
                       OR option_name LIKE %s
                   )
                 ORDER BY option_id ASC
                 LIMIT %d",
                $afterOptionId,
                $this->escapeLike(self::REFUND_ATTEMPT_PREFIX, $wpdb) . '%',
                $this->escapeLike(self::REFUND_LOCK_PREFIX, $wpdb) . '%',
                $this->escapeLike(self::MIT_ATTEMPT_PREFIX, $wpdb) . '%',
                $this->escapeLike(self::MIT_LOCK_PREFIX, $wpdb) . '%',
                $this->escapeLike(self::PROCESSED_CONTEXT_PREFIX, $wpdb) . '%',
                $limit
            );

            if (!is_string($sql)) {
                return [];
            }

            $results = $wpdb->get_results($sql, 'ARRAY_A');
            if (!is_array($results)) {
                return [];
            }

            $rows = [];
            foreach ($results as $row) {
                if (!is_array($row) || !isset($row['option_name'])) {
                    continue;
                }

                $rows[] = [
                    'option_id' => (int) ($row['option_id'] ?? 0),
                    'option_name' => (string) $row['option_name'],
                    'option_value' => $this->decodeValue($row['option_value'] ?? null),
                ];
            }

            return $rows;
        }

        return [];
    }

    private function isPrunable(string $optionName, mixed $value, int $cutoff): bool
    {
        if (
            str_starts_with($optionName, self::REFUND_LOCK_PREFIX)
            || str_starts_with($optionName, self::MIT_LOCK_PREFIX)
        ) {
            return false;
        }

        if (str_starts_with($optionName, self::REFUND_ATTEMPT_PREFIX)) {
            if (!is_array($value)) {
                return false;
            }

            $status = (string) ($value['status'] ?? '');
            if (in_array($status, ['success', 'rejected', 'unknown'], true)) {
                $completedAt = (int) ($value['completed_at'] ?? 0);

                return $completedAt > 0 && $completedAt < $cutoff;
            }

            if ($status === 'pending') {
                $expiresAt = (int) ($value['expires_at'] ?? 0);

                return $expiresAt > 0 && $expiresAt < $cutoff;
            }

            return false;
        }

        if (str_starts_with($optionName, self::MIT_ATTEMPT_PREFIX)) {
            if (!is_array($value)) {
                return false;
            }

            $status = (string) ($value['status'] ?? '');
            if (in_array($status, ['success', 'rejected', 'unknown', 'remote_success_needs_review'], true)) {
                $completedAt = (int) ($value['completed_at'] ?? 0);

                return $completedAt > 0 && $completedAt < $cutoff;
            }

            return false;
        }

        if (str_starts_with($optionName, self::PROCESSED_CONTEXT_PREFIX)) {
            if (!is_array($value)) {
                return false;
            }

            $processedAt = (int) ($value['processed_at'] ?? 0);

            return $processedAt > 0 && $processedAt < $cutoff;
        }

        return false;
    }

    private function decodeValue(mixed $raw): mixed
    {
        if (!is_string($raw)) {
            return $raw;
        }

        if (function_exists('maybe_unserialize')) {
            return maybe_unserialize($raw);
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return $raw;
        }

        if (preg_match('/^(a|i|b|d|s|N):/', $trimmed) === 1) {
            $decoded = @unserialize($trimmed, ['allowed_classes' => false]);
            if ($decoded !== false || $trimmed === 'b:0;') {
                return $decoded;
            }
        }

        return $raw;
    }

    private function escapeLike(string $prefix, object $wpdb): string
    {
        if (method_exists($wpdb, 'esc_like')) {
            return (string) $wpdb->esc_like($prefix);
        }

        return addcslashes($prefix, '_%\\');
    }
}
