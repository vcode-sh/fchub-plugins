<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

/**
 * Executes admin listing, paginated search, status-group count, outstanding-balance
 * aggregation, and batch customer lookup queries over payment-plan schedules.
 */
final readonly class ScheduleReportingQuery
{
    /**
     * @var array<string, list<string>>
     */
    private const STATUS_GROUPS = [
        // An expired plan has lost its payment link, not its debt.
        'attention' => ['due', 'overdue', 'manual_required', 'retry_scheduled', 'failed', 'expired'],
        'active' => ['pending', 'auto_scheduled', 'due', 'overdue', 'manual_required', 'retry_scheduled', 'processing', 'failed', 'expired'],
        'paid' => ['paid'],
        'closed' => ['canceled'],
    ];

    public function __construct(private \wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{
     *     items: list<array<string, mixed>>,
     *     total: int,
     *     page: int,
     *     per_page: int,
     *     total_pages: int
     * }
     */
    public function queryPaginated(array $filters = []): array
    {
        $status = is_scalar($filters['status'] ?? null) ? sanitize_key((string) $filters['status']) : 'all';
        if ($status === '') {
            $status = 'all';
        }

        $search = is_scalar($filters['search'] ?? null) ? trim((string) $filters['search']) : '';
        $page = max(1, is_numeric($filters['page'] ?? null) ? (int) $filters['page'] : 1);
        $perPage = max(1, min(100, is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 25));
        $offset = ($page - 1) * $perPage;

        $table = $this->table();
        $joins = '';
        $where = [];
        $args = [];

        $statusList = $this->statusesForFilter($status);
        if ($statusList !== []) {
            $placeholders = implode(', ', array_fill(0, count($statusList), '%s'));
            $where[] = "s.status IN ({$placeholders})";
            array_push($args, ...$statusList);
        }

        if ($search !== '') {
            $postsTable = $this->wpdb->prefix . 'posts';
            $customersTable = $this->wpdb->prefix . 'fct_customers';
            $joins = " LEFT JOIN {$postsTable} p ON p.ID = s.product_id LEFT JOIN {$customersTable} c ON c.id = s.customer_id";
            $like = '%' . $this->escapeLike($search) . '%';

            if (ctype_digit($search)) {
                $numeric = (int) $search;
                $where[] = '(s.id = %d OR s.deposit_order_id = %d OR s.balance_order_id = %d OR s.native_renewal_order_id = %d OR s.uuid LIKE %s OR p.post_title LIKE %s OR c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s)';
                array_push($args, $numeric, $numeric, $numeric, $numeric, $like, $like, $like, $like, $like);
            } else {
                $where[] = "(s.uuid LIKE %s OR p.post_title LIKE %s OR c.email LIKE %s OR c.first_name LIKE %s OR c.last_name LIKE %s OR CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, '')) LIKE %s)";
                array_push($args, $like, $like, $like, $like, $like, $like);
            }
        }

        $whereSql = $where !== [] ? ' WHERE ' . implode(' AND ', $where) : '';
        $orderBy = in_array($status, ['attention', 'active'], true)
            ? 'ORDER BY s.due_at_gmt ASC, s.id DESC'
            : 'ORDER BY s.id DESC';

        $countSql = "SELECT COUNT(*) FROM {$table} s{$joins}{$whereSql}";
        $total = (int) $this->wpdb->get_var(
            $args !== [] ? $this->wpdb->prepare($countSql, ...$args) : $countSql,
        );

        $dataSql = "SELECT s.* FROM {$table} s{$joins}{$whereSql} {$orderBy} LIMIT %d OFFSET %d";
        $dataArgs = [...$args, $perPage, $offset];
        $rows = $this->wpdb->get_results($this->wpdb->prepare($dataSql, ...$dataArgs), Sql::arrayMode());

        $items = array_values(array_map(
            static fn (array $row): array => ScheduleRepository::hydrateRow($row),
            array_filter($rows, 'is_array'),
        ));

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /**
     * @return array{all: int, attention: int, active: int, paid: int, closed: int}
     */
    public function statusCounts(): array
    {
        $rows = $this->wpdb->get_results(
            "SELECT status, COUNT(*) AS total FROM {$this->table()} GROUP BY status",
            Sql::arrayMode(),
        );

        $counts = [
            'all' => 0,
            'attention' => 0,
            'active' => 0,
            'paid' => 0,
            'closed' => 0,
        ];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $status = is_scalar($row['status'] ?? null) ? (string) $row['status'] : '';
            $total = is_numeric($row['total'] ?? null) ? (int) $row['total'] : 0;
            if ($total <= 0) {
                continue;
            }

            $counts['all'] += $total;

            foreach (self::STATUS_GROUPS as $group => $statuses) {
                if (in_array($status, $statuses, true)) {
                    $counts[$group] += $total;
                }
            }
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    public function outstandingByCurrency(): array
    {
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT currency, SUM(balance_amount) AS total FROM {$this->table()} WHERE status NOT IN (%s, %s) GROUP BY currency",
            'paid',
            'canceled',
        ), Sql::arrayMode());

        $summary = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $currency = is_scalar($row['currency'] ?? null) ? strtoupper(trim((string) $row['currency'])) : '';
            $total = is_numeric($row['total'] ?? null) ? (int) $row['total'] : 0;
            if ($currency !== '' && $total > 0) {
                $summary[$currency] = $total;
            }
        }

        ksort($summary);

        return $summary;
    }

    /**
     * Batch-load FluentCart customer email and name for schedule presentation.
     *
     * @param list<int> $customerIds
     * @return array<int, array{email: string, name: string}>
     */
    public function customersByIds(array $customerIds): array
    {
        $ids = array_values(array_unique(array_filter($customerIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $table = $this->wpdb->prefix . 'fct_customers';
        $placeholders = implode(', ', array_fill(0, count($ids), '%d'));
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT id, email, first_name, last_name FROM {$table} WHERE id IN ({$placeholders})",
            ...$ids,
        ), Sql::arrayMode());

        $customers = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_numeric($row['id'] ?? null)) {
                continue;
            }

            $id = (int) $row['id'];
            $email = is_scalar($row['email'] ?? null) ? trim((string) $row['email']) : '';
            $first = is_scalar($row['first_name'] ?? null) ? trim((string) $row['first_name']) : '';
            $last = is_scalar($row['last_name'] ?? null) ? trim((string) $row['last_name']) : '';

            $customers[$id] = [
                'email' => $email,
                'name' => trim($first . ' ' . $last),
            ];
        }

        return $customers;
    }

    private function table(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_schedules';
    }

    /**
     * @return list<string>
     */
    private function statusesForFilter(string $status): array
    {
        if ($status === '' || $status === 'all') {
            return [];
        }

        if (isset(self::STATUS_GROUPS[$status])) {
            return self::STATUS_GROUPS[$status];
        }

        $known = array_merge(...array_values(self::STATUS_GROUPS));

        return in_array($status, $known, true) ? [$status] : [];
    }

    private function escapeLike(string $value): string
    {
        if (method_exists($this->wpdb, 'esc_like')) {
            return (string) $this->wpdb->esc_like($value);
        }

        return addcslashes($value, '_%\\');
    }
}
