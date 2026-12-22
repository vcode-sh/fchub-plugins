<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Storage;

// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

final class FakeWpdb extends \wpdb
{
    public string $prefix = 'wp_';
    public int $insert_id = 0;
    public string $last_error = '';

    /** @var array<string, list<array<string, mixed>>> */
    public array $tables = [];

    /** @var list<array{query: string, args: list<mixed>}> */
    public array $preparedQueries = [];

    /** @var array{query: string, args: list<mixed>}|null */
    private ?array $lastPrepared = null;

    private int $nextId = 1;

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    }

    public function prepare(string $query, mixed ...$args): string
    {
        $args = count($args) === 1 && is_array($args[0]) ? array_values($args[0]) : $args;
        $this->lastPrepared = ['query' => $query, 'args' => array_values($args)];
        $this->preparedQueries[] = $this->lastPrepared;

        return 'prepared:' . count($this->preparedQueries);
    }

    public function query(string $query): int|false
    {
        $prepared = $this->lastPrepared ?? ['query' => $query, 'args' => []];

        if (str_starts_with($prepared['query'], 'INSERT INTO ')) {
            return $this->insertPrepared($prepared['query'], $prepared['args']);
        }

        if (str_starts_with($prepared['query'], 'UPDATE ')) {
            return $this->updatePrepared($prepared['query'], $prepared['args']);
        }

        return 1;
    }

    public function esc_like(string $text): string
    {
        return addcslashes($text, '_%\\');
    }

    public function get_var(string $query): string|int|float|null
    {
        $resolved = $this->resolveQuery($query);
        $preparedQuery = $resolved['query'];
        $args = $resolved['args'];

        if (str_contains($preparedQuery, 'SELECT COUNT(*)')) {
            return count($this->selectRows($preparedQuery, $args));
        }

        $rows = $this->selectRows($preparedQuery, $args);
        $column = match (true) {
            str_contains($preparedQuery, 'SELECT meta_value') => 'meta_value',
            str_contains($preparedQuery, 'SELECT item_price') => 'item_price',
            str_contains($preparedQuery, 'SELECT post_id') => 'post_id',
            str_contains($preparedQuery, 'SELECT user_id') => 'user_id',
            str_contains($preparedQuery, 'SELECT default_variation_id') => 'default_variation_id',
            default => 'id',
        };

        $value = $rows[0][$column] ?? null;

        return is_string($value) || is_int($value) || is_float($value) || $value === null ? $value : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get_row(string $query, string $output = OBJECT): ?array
    {
        unset($output);
        $resolved = $this->resolveQuery($query);

        return $this->selectRows($resolved['query'], $resolved['args'])[0] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_results(string $query, string $output = OBJECT): array
    {
        unset($output);
        $resolved = $this->resolveQuery($query);

        return $this->selectRows($resolved['query'], $resolved['args']);
    }

    /**
     * @return array{query: string, args: list<mixed>}
     */
    private function resolveQuery(string $query): array
    {
        if (str_starts_with($query, 'prepared:') && $this->lastPrepared !== null) {
            return $this->lastPrepared;
        }

        return ['query' => $query, 'args' => []];
    }

    /**
     * @param list<mixed> $args
     */
    private function insertPrepared(string $query, array $args): int
    {
        preg_match('/INSERT INTO ([A-Za-z0-9_]+) \((.*?)\) VALUES \((.*?)\)$/s', $query, $matches);
        $table = $matches[1];
        $columns = array_map(static fn (string $column): string => trim($column, ' `'), explode(', ', $matches[2]));
        $tokens = explode(', ', $matches[3]);
        $row = [];
        $argumentIndex = 0;

        foreach ($columns as $index => $column) {
            $row[$column] = $tokens[$index] === 'NULL' ? null : $args[$argumentIndex++];
        }

        $row['id'] ??= $this->nextId++;
        $this->insert_id = (int) $row['id'];
        $this->tables[$table][] = $row;

        return 1;
    }

    /**
     * @param list<mixed> $args
     */
    private function updatePrepared(string $query, array $args): int
    {
        if (str_contains($query, 'locked_at_gmt IS NULL OR locked_at_gmt <= %s OR lock_token = %s')) {
            return $this->acquireScheduleLockPrepared($query, $args);
        }

        if (str_contains($query, 'status IN') && str_contains($query, 'locked_at_gmt <= %s')) {
            return $this->acquireLockPrepared($query, $args);
        }

        preg_match('/UPDATE ([A-Za-z0-9_]+) SET (.*?) WHERE (.*)$/s', $query, $matches);
        $table = $matches[1];
        $setParts = explode(', ', $matches[2]);
        $whereParts = explode(' AND ', $matches[3]);
        $argumentIndex = 0;
        $updates = [];
        $where = [];

        foreach ($setParts as $part) {
            preg_match('/`([A-Za-z0-9_]+)` = (NULL|%d|%s)/', $part, $setMatch);
            $updates[$setMatch[1]] = $setMatch[2] === 'NULL' ? null : $args[$argumentIndex++];
        }

        foreach ($whereParts as $part) {
            preg_match('/`([A-Za-z0-9_]+)` = (NULL|%d|%s)|`([A-Za-z0-9_]+)` IS NULL/', $part, $whereMatch);
            $column = $whereMatch[1] !== '' ? $whereMatch[1] : $whereMatch[3];
            $where[$column] = str_contains($part, 'IS NULL') ? null : $args[$argumentIndex++];
        }

        foreach ($this->tables[$table] ?? [] as $index => $row) {
            if ($this->rowMatches($row, $where)) {
                $this->tables[$table][$index] = array_replace($row, $updates);

                return 1;
            }
        }

        return 0;
    }

    /**
     * @param list<mixed> $args
     */
    private function acquireScheduleLockPrepared(string $query, array $args): int
    {
        preg_match('/UPDATE ([A-Za-z0-9_]+)/', $query, $matches);
        $table = $matches[1] ?? '';
        $lockedAt = (string) ($args[0] ?? '');
        $token = (string) ($args[1] ?? '');
        $updatedAt = (string) ($args[2] ?? '');
        $id = (int) ($args[3] ?? 0);
        $staleBefore = (string) ($args[4] ?? '');
        $matchToken = (string) ($args[5] ?? '');

        foreach ($this->tables[$table] ?? [] as $index => $row) {
            if ((int) ($row['id'] ?? 0) !== $id) {
                continue;
            }

            $currentLockedAt = $row['locked_at_gmt'] ?? null;
            $currentToken = (string) ($row['lock_token'] ?? '');
            $canAcquire = $currentLockedAt === null
                || $currentLockedAt === ''
                || (string) $currentLockedAt <= $staleBefore
                || $currentToken === $matchToken;

            if (! $canAcquire) {
                return 0;
            }

            $this->tables[$table][$index] = array_replace($row, [
                'locked_at_gmt' => $lockedAt,
                'lock_token' => $token,
                'updated_at_gmt' => $updatedAt,
            ]);

            return 1;
        }

        return 0;
    }

    /**
     * @param list<mixed> $args
     */
    private function acquireLockPrepared(string $query, array $args): int
    {
        preg_match('/UPDATE ([A-Za-z0-9_]+)/', $query, $matches);
        $table = $matches[1] ?? '';
        $status = (string) ($args[0] ?? 'processing');
        $lockedAt = (string) ($args[1] ?? '');
        $token = (string) ($args[2] ?? '');
        $updatedAt = (string) ($args[3] ?? '');
        $id = (int) ($args[4] ?? 0);
        $staleBefore = (string) end($args);
        $allowedStatuses = array_map('strval', array_slice($args, 5, -1));

        foreach ($this->tables[$table] ?? [] as $index => $row) {
            if ((int) ($row['id'] ?? 0) !== $id || ! in_array((string) ($row['status'] ?? ''), $allowedStatuses, true)) {
                continue;
            }

            $currentToken = trim((string) ($row['lock_token'] ?? ''));
            $currentLockedAt = trim((string) ($row['locked_at_gmt'] ?? ''));
            if ($currentToken !== '' && $currentLockedAt !== '' && $currentLockedAt > $staleBefore) {
                return 0;
            }

            $this->tables[$table][$index] = array_replace($row, [
                'status' => $status,
                'locked_at_gmt' => $lockedAt,
                'lock_token' => $token,
                'updated_at_gmt' => $updatedAt,
            ]);

            return 1;
        }

        return 0;
    }

    /**
     * @param list<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function selectRows(string $query, array $args): array
    {
        preg_match('/FROM ([A-Za-z0-9_]+)/', $query, $matches);
        $table = $matches[1] ?? '';
        $rows = $this->tables[$table] ?? [];

        if (str_contains($query, 'SELECT status, COUNT(*) AS total') && str_contains($query, 'GROUP BY status')) {
            $grouped = [];
            foreach ($rows as $row) {
                $status = (string) ($row['status'] ?? '');
                $grouped[$status] = ($grouped[$status] ?? 0) + 1;
            }
            $result = [];
            foreach ($grouped as $status => $total) {
                $result[] = ['status' => $status, 'total' => $total];
            }

            return $result;
        }

        if (str_contains($query, 'SELECT currency, SUM(balance_amount) AS total') && str_contains($query, 'GROUP BY currency')) {
            $excluded = array_map('strval', $args);
            $grouped = [];
            foreach ($rows as $row) {
                if (in_array((string) ($row['status'] ?? ''), $excluded, true)) {
                    continue;
                }
                $currency = (string) ($row['currency'] ?? '');
                $grouped[$currency] = ($grouped[$currency] ?? 0) + (int) ($row['balance_amount'] ?? 0);
            }
            $result = [];
            foreach ($grouped as $currency => $total) {
                $result[] = ['currency' => $currency, 'total' => $total];
            }

            return $result;
        }

        if (str_contains($query, 'FROM ' . $this->prefix . 'fct_customers') && str_contains($query, 'WHERE id IN (')) {
            $ids = array_map('intval', $args);

            return array_values(array_filter(
                $rows,
                static fn (array $row): bool => in_array((int) ($row['id'] ?? 0), $ids, true),
            ));
        }

        if (str_contains($query, "FROM {$this->prefix}fchub_payment_plan_schedules s")) {
            return $this->selectPaginatedSchedules($rows, $query, $args);
        }

        if (str_contains($query, 'object_id IN (')) {
            $metaKey = (string) end($args);
            $objectType = (string) ($args[count($args) - 2] ?? '');
            $ids = array_map('intval', array_slice($args, 0, -2));

            return array_values(array_filter(
                $rows,
                static fn (array $row): bool => in_array((int) ($row['object_id'] ?? 0), $ids, true)
                    && (string) ($row['object_type'] ?? '') === $objectType
                    && (string) ($row['meta_key'] ?? '') === $metaKey,
            ));
        }

        if (str_contains($query, 'object_id = %d')) {
            return $this->filter($rows, [
                'object_id' => (int) $args[0],
                'object_type' => $args[1],
                'meta_key' => $args[2],
            ]);
        }

        if (str_contains($query, 'order_id IN (')) {
            $metaKey = (string) end($args);
            $ids = array_map('intval', array_slice($args, 0, -1));

            return array_values(array_filter(
                $rows,
                static fn (array $row): bool => in_array((int) ($row['order_id'] ?? 0), $ids, true)
                    && (string) ($row['meta_key'] ?? '') === $metaKey,
            ));
        }

        if (str_contains($query, 'post_id IN (')) {
            if (str_contains($query, 'item_status = %s')) {
                $status = (string) end($args);
                $ids = array_map('intval', array_slice($args, 0, -1));

                return array_values(array_filter(
                    $rows,
                    static fn (array $row): bool => in_array((int) ($row['post_id'] ?? 0), $ids, true)
                        && (string) ($row['item_status'] ?? '') === $status,
                ));
            }

            $ids = array_map('intval', $args);

            return array_values(array_filter(
                $rows,
                static fn (array $row): bool => in_array((int) ($row['post_id'] ?? 0), $ids, true),
            ));
        }

        if (str_contains($query, 'deposit_order_id = %d OR balance_order_id = %d OR native_renewal_order_id = %d')) {
            $orderId = (int) $args[0];

            return array_values(array_filter(
                $rows,
                static fn (array $row): bool => (int) ($row['deposit_order_id'] ?? 0) === $orderId
                    || (int) ($row['balance_order_id'] ?? 0) === $orderId
                    || (int) ($row['native_renewal_order_id'] ?? 0) === $orderId,
            ));
        }

        if (str_contains($query, 'customer_id = %d OR user_id = %d')) {
            $customerId = (int) $args[0];
            $userId = (int) $args[1];

            return array_values(array_filter(
                $rows,
                static fn (array $row): bool => (int) ($row['customer_id'] ?? 0) === $customerId
                    || (int) ($row['user_id'] ?? 0) === $userId,
            ));
        }

        if (str_contains($query, 'post_id = %d AND item_status = %s')) {
            $matchingRows = $this->filter($rows, ['post_id' => (int) $args[0], 'item_status' => $args[1]]);

            if (str_contains($query, 'MIN(item_price) AS min_price')) {
                $prices = array_values(array_filter(
                    array_map(static fn (array $row): int => (int) ($row['item_price'] ?? 0), $matchingRows),
                    static fn (int $price): bool => $price > 0,
                ));

                return $prices === [] ? [] : [[
                    'min_price' => min($prices),
                    'max_price' => max($prices),
                ]];
            }

            return $matchingRows;
        }

        if (str_contains($query, 'id = %d AND item_status = %s')) {
            return $this->filter($rows, ['id' => (int) $args[0], 'item_status' => $args[1]]);
        }

        if (preg_match('/(?:`id`| id) = %d\b/', $query) === 1) {
            return $this->filter($rows, ['id' => (int) $args[0]]);
        }

        if (str_contains($query, 'post_id = %d')) {
            return $this->filter($rows, ['post_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'schedule_id = %d AND attempt_no = %d')) {
            return $this->filter($rows, ['schedule_id' => (int) $args[0], 'attempt_no' => (int) $args[1]]);
        }

        if (str_contains($query, 'deposit_order_id = %d')) {
            return $this->filter($rows, ['deposit_order_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'balance_order_id = %d')) {
            return $this->filter($rows, ['balance_order_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'fluentcart_subscription_id = %d')) {
            return $this->filter($rows, ['fluentcart_subscription_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'native_renewal_order_id = %d')) {
            return $this->filter($rows, ['native_renewal_order_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'payment_method = %s')) {
            return $this->filter($rows, ['payment_method' => $args[0]]);
        }

        if (str_contains($query, 'uuid = %s')) {
            return $this->filter($rows, ['uuid' => $args[0]]);
        }

        if (str_contains($query, 'schedule_id = %d')) {
            return $this->filter($rows, ['schedule_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'user_id = %d')) {
            return $this->filter($rows, ['user_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'customer_id = %d')) {
            return $this->filter($rows, ['customer_id' => (int) $args[0]]);
        }

        if (str_contains($query, 'id > %d AND status NOT IN (%s, %s, %s, %s)')) {
            return array_slice(array_values(array_filter(
                $rows,
                static fn (array $row): bool => (int) ($row['id'] ?? 0) > (int) $args[0]
                    && ! in_array((string) ($row['status'] ?? ''), array_slice($args, 1, 4), true),
            )), 0, (int) $args[5]);
        }

        if (str_contains($query, 'id = %d')) {
            return $this->filter($rows, ['id' => (int) $args[0]]);
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function selectPaginatedSchedules(array $rows, string $query, array $args): array
    {
        $argIndex = 0;

        if (preg_match('/s\.status IN \(([^)]+)\)/', $query, $statusMatch) === 1) {
            $count = substr_count($statusMatch[1], '%s');
            $allowedStatuses = array_map('strval', array_slice($args, $argIndex, $count));
            $argIndex += $count;
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => in_array((string) ($row['status'] ?? ''), $allowedStatuses, true),
            ));
        }

        if (str_contains($query, 's.uuid LIKE %s')) {
            $isNumericSearch = str_contains($query, 's.id = %d');
            $numeric = null;
            if ($isNumericSearch) {
                $numeric = (int) ($args[$argIndex] ?? 0);
                $argIndex += 4;
            }
            $likeArg = (string) ($args[$argIndex] ?? '');
            $needle = strtolower(trim($likeArg, '%'));
            $needle = str_replace(['\\_', '\\%', '\\\\'], ['_', '%', '\\'], $needle);
            $argIndex += $isNumericSearch ? 5 : 6;

            $postsById = [];
            foreach ($this->tables[$this->prefix . 'posts'] ?? [] as $post) {
                $postsById[(int) ($post['ID'] ?? 0)] = strtolower((string) ($post['post_title'] ?? ''));
            }

            $customersById = [];
            foreach ($this->tables[$this->prefix . 'fct_customers'] ?? [] as $customer) {
                $cid = (int) ($customer['id'] ?? 0);
                $customersById[$cid] = strtolower(trim(
                    (string) ($customer['email'] ?? '') . ' '
                    . (string) ($customer['first_name'] ?? '') . ' '
                    . (string) ($customer['last_name'] ?? ''),
                ));
            }

            $rows = array_values(array_filter(
                $rows,
                static function (array $row) use ($numeric, $needle, $postsById, $customersById): bool {
                    if (
                        $numeric !== null && (
                        (int) ($row['id'] ?? 0) === $numeric
                        || (int) ($row['deposit_order_id'] ?? 0) === $numeric
                        || (int) ($row['balance_order_id'] ?? 0) === $numeric
                        || (int) ($row['native_renewal_order_id'] ?? 0) === $numeric
                        )
                    ) {
                        return true;
                    }

                    if ($needle === '') {
                        return true;
                    }

                    $haystack = strtolower((string) ($row['uuid'] ?? ''))
                        . ' ' . ($postsById[(int) ($row['product_id'] ?? 0)] ?? '')
                        . ' ' . ($customersById[(int) ($row['customer_id'] ?? 0)] ?? '');

                    return str_contains($haystack, $needle);
                },
            ));
        }

        if (str_contains($query, 'ORDER BY s.due_at_gmt ASC, s.id DESC')) {
            usort($rows, static function (array $left, array $right): int {
                $dueCmp = strcmp((string) ($left['due_at_gmt'] ?? ''), (string) ($right['due_at_gmt'] ?? ''));

                return $dueCmp !== 0 ? $dueCmp : ((int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0));
            });
        } elseif (str_contains($query, 'ORDER BY s.id DESC')) {
            usort($rows, static fn (array $left, array $right): int => (int) ($right['id'] ?? 0) <=> (int) ($left['id'] ?? 0));
        }

        if (str_contains($query, 'LIMIT %d OFFSET %d')) {
            $limit = max(1, (int) ($args[$argIndex] ?? 25));
            $offset = max(0, (int) ($args[$argIndex + 1] ?? 0));

            return array_slice($rows, $offset, $limit);
        }

        return $rows;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $where
     * @return list<array<string, mixed>>
     */
    private function filter(array $rows, array $where): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => $this->rowMatches($row, $where)));
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    private function rowMatches(array $row, array $where): bool
    {
        foreach ($where as $column => $value) {
            if (($row[$column] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }
}
