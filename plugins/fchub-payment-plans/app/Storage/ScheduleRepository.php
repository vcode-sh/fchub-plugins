<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Support\Json;

/**
 * Persists, locks, and looks up payment-plan schedule records by identity, order,
 * subscription, customer, or runtime processing state.
 */
final class ScheduleRepository
{
    private ?ScheduleReportingQuery $reportingQuery = null;

    public function __construct(private readonly \wpdb $wpdb)
    {
    }

    public function reporting(): ScheduleReportingQuery
    {
        return $this->reportingQuery ??= new ScheduleReportingQuery($this->wpdb);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        $depositOrderId = (int) ($data['deposit_order_id'] ?? 0);
        if ($depositOrderId <= 0) {
            throw new \InvalidArgumentException('A deposit order ID is required to create a payment-plan schedule.');
        }

        $existingId = $this->findIdByDepositOrderId($depositOrderId);
        if ($existingId > 0) {
            return $existingId;
        }

        try {
            $id = Sql::insert($this->wpdb, $this->table(), $this->normalise($data));
        } catch (\RuntimeException $exception) {
            $existingId = $this->findIdByDepositOrderId($depositOrderId);
            if ($existingId > 0) {
                return $existingId;
            }

            throw $exception;
        }

        return $id > 0 ? $id : $this->findIdByDepositOrderId($depositOrderId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE id = %d LIMIT 1",
            $id,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByUuid(string $uuid): ?array
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE uuid = %s LIMIT 1",
            $uuid,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByDepositOrderId(int $depositOrderId): ?array
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE deposit_order_id = %d LIMIT 1",
            $depositOrderId,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByBalanceOrderId(int $balanceOrderId): ?array
    {
        if ($balanceOrderId <= 0) {
            return null;
        }

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE balance_order_id = %d LIMIT 1",
            $balanceOrderId,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySubscriptionId(int $subscriptionId): ?array
    {
        if ($subscriptionId <= 0) {
            return null;
        }

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE fluentcart_subscription_id = %d LIMIT 1",
            $subscriptionId,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByRenewalOrderId(int $orderId): ?array
    {
        if ($orderId <= 0) {
            return null;
        }

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE native_renewal_order_id = %d LIMIT 1",
            $orderId,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByAnyOrderId(int $orderId): ?array
    {
        if ($orderId <= 0) {
            return null;
        }

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE deposit_order_id = %d OR balance_order_id = %d OR native_renewal_order_id = %d LIMIT 1",
            $orderId,
            $orderId,
            $orderId,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function latestByPaymentMethod(string $paymentMethod): ?array
    {
        $paymentMethod = sanitize_key($paymentMethod);
        if ($paymentMethod === '') {
            return null;
        }

        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE payment_method = %s ORDER BY updated_at_gmt DESC, id DESC LIMIT 1",
            $paymentMethod,
        ), Sql::arrayMode());

        return is_array($row) ? self::hydrateRow($row) : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $allowed = array_intersect_key($data, array_flip($this->updatableColumns()));

        if ($allowed === []) {
            return true;
        }

        if (array_key_exists('config', $allowed)) {
            $allowed['config'] = is_array($allowed['config']) ? Json::encodeArray($allowed['config']) : $allowed['config'];
        }

        $allowed['updated_at_gmt'] = $this->now();

        return Sql::update($this->wpdb, $this->table(), $allowed, ['id' => $id]);
    }

    public function acquireLock(int $id, string $token, string $nowGmt, string $staleBeforeGmt): bool
    {
        if ($id <= 0 || trim($token) === '') {
            return false;
        }

        $sql = $this->wpdb->prepare(
            "UPDATE {$this->table()}
                SET locked_at_gmt = %s, lock_token = %s, updated_at_gmt = %s
                WHERE id = %d
                  AND (locked_at_gmt IS NULL OR locked_at_gmt <= %s OR lock_token = %s)",
            $nowGmt,
            $token,
            $this->now(),
            $id,
            $staleBeforeGmt,
            $token,
        );

        $affected = $this->wpdb->query($sql);

        return is_int($affected) && $affected > 0;
    }

    public function releaseLock(int $id, string $token): bool
    {
        if ($id <= 0 || trim($token) === '') {
            return false;
        }

        $sql = $this->wpdb->prepare(
            "UPDATE {$this->table()} SET `locked_at_gmt` = NULL, `lock_token` = NULL, `updated_at_gmt` = %s WHERE `id` = %d AND `lock_token` = %s",
            $this->now(),
            $id,
            $token,
        );

        $affected = $this->wpdb->query($sql);

        return is_int($affected) && $affected > 0;
    }

    /**
     * Schedules that jobs still act on, in id order.
     *
     * @return list<array<string, mixed>>
     */
    public function findOpenAfter(int $afterId, int $limit): array
    {
        $closed = array_map(static fn (ScheduleStatus $status): string => $status->value, ScheduleStatus::closed());
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE id > %d AND status NOT IN (%s, %s, %s, %s) ORDER BY id ASC LIMIT %d",
            $afterId,
            ...$closed,
            ...[max(1, $limit)],
        ), Sql::arrayMode());

        return array_values(array_map(
            static fn (array $row): array => self::hydrateRow($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(int $limit = 50): array
    {
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} ORDER BY due_at_gmt ASC LIMIT %d",
            max(1, $limit),
        ), Sql::arrayMode());

        return array_values(array_map(
            static fn (array $row): array => self::hydrateRow($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findForUser(int $userId, int $limit = 50): array
    {
        if ($userId <= 0) {
            return [];
        }

        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE user_id = %d ORDER BY due_at_gmt ASC LIMIT %d",
            $userId,
            max(1, $limit),
        ), Sql::arrayMode());

        return array_values(array_map(
            static fn (array $row): array => self::hydrateRow($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findForCustomer(int $customerId, int $limit = 50): array
    {
        if ($customerId <= 0) {
            return [];
        }

        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE customer_id = %d ORDER BY due_at_gmt ASC LIMIT %d",
            $customerId,
            max(1, $limit),
        ), Sql::arrayMode());

        return array_values(array_map(
            static fn (array $row): array => self::hydrateRow($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findForCustomerOrUser(int $customerId, int $userId, int $limit = 50): array
    {
        if ($customerId <= 0 && $userId <= 0) {
            return [];
        }

        if ($customerId > 0 && $userId <= 0) {
            return $this->findForCustomer($customerId, $limit);
        }

        if ($userId > 0 && $customerId <= 0) {
            return $this->findForUser($userId, $limit);
        }

        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE customer_id = %d OR user_id = %d ORDER BY due_at_gmt ASC LIMIT %d",
            $customerId,
            $userId,
            max(1, $limit),
        ), Sql::arrayMode());

        return array_values(array_map(
            static fn (array $row): array => self::hydrateRow($row),
            array_filter($rows, 'is_array'),
        ));
    }

    public function table(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_schedules';
    }

    /**
     * Hydrates a raw database schedule row into typed scalar columns and decoded config.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function hydrateRow(array $row): array
    {
        foreach (self::integerColumns() as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int) $row[$column];
            }
        }

        $row['config'] = Json::decodeArray($row['config'] ?? []);

        return $row;
    }

    private function findIdByDepositOrderId(int $depositOrderId): int
    {
        return (int) $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE deposit_order_id = %d LIMIT 1",
            $depositOrderId,
        ));
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalise(array $data): array
    {
        $now = $this->now();

        return [
            'uuid' => (string) ($data['uuid'] ?? $this->uuid()),
            'status' => (string) ($data['status'] ?? 'pending'),
            'customer_id' => (int) ($data['customer_id'] ?? 0),
            'user_id' => $this->nullableInt($data['user_id'] ?? null),
            'deposit_order_id' => (int) $data['deposit_order_id'],
            'balance_order_id' => $this->nullableInt($data['balance_order_id'] ?? null),
            'fluentcart_subscription_id' => $this->nullableInt($data['fluentcart_subscription_id'] ?? null),
            'native_renewal_order_id' => $this->nullableInt($data['native_renewal_order_id'] ?? null),
            'product_id' => (int) ($data['product_id'] ?? 0),
            'variation_id' => (int) ($data['variation_id'] ?? 0),
            'plan_kind' => (string) ($data['plan_kind'] ?? 'deposit'),
            'event_start_at_gmt' => $this->nullableString($data['event_start_at_gmt'] ?? null),
            'event_end_at_gmt' => $this->nullableString($data['event_end_at_gmt'] ?? null),
            'event_timezone' => $this->nullableString($data['event_timezone'] ?? null),
            'due_rule_type' => (string) ($data['due_rule_type'] ?? 'fixed_date'),
            'due_rule_value' => $this->nullableString($data['due_rule_value'] ?? null),
            'late_purchase_policy' => (string) ($data['late_purchase_policy'] ?? 'pay_full_now'),
            'capacity_policy' => (string) ($data['capacity_policy'] ?? 'none'),
            'currency' => (string) ($data['currency'] ?? 'USD'),
            'product_total' => (int) ($data['product_total'] ?? 0),
            'deposit_amount' => (int) ($data['deposit_amount'] ?? 0),
            'balance_amount' => (int) ($data['balance_amount'] ?? 0),
            'tax_amount' => (int) ($data['tax_amount'] ?? 0),
            'shipping_amount' => (int) ($data['shipping_amount'] ?? 0),
            'fee_amount' => (int) ($data['fee_amount'] ?? 0),
            'due_at_gmt' => (string) ($data['due_at_gmt'] ?? $now),
            'due_at_local' => (string) ($data['due_at_local'] ?? ($data['due_at_gmt'] ?? $now)),
            'due_timezone' => (string) ($data['due_timezone'] ?? 'UTC'),
            'payment_method' => $this->nullableString($data['payment_method'] ?? null),
            'collection_mode' => (string) ($data['collection_mode'] ?? 'manual'),
            'collection_engine' => (string) ($data['collection_engine'] ?? 'native_payment_link'),
            'native_subscription_uuid' => $this->nullableString($data['native_subscription_uuid'] ?? null),
            'native_subscription_status' => $this->nullableString($data['native_subscription_status'] ?? null),
            'deposit_transaction_id' => $this->nullableInt($data['deposit_transaction_id'] ?? null),
            'balance_transaction_id' => $this->nullableInt($data['balance_transaction_id'] ?? null),
            'attempt_count' => (int) ($data['attempt_count'] ?? 0),
            'next_retry_at_gmt' => $this->nullableString($data['next_retry_at_gmt'] ?? null),
            'locked_at_gmt' => $this->nullableString($data['locked_at_gmt'] ?? null),
            'lock_token' => $this->nullableString($data['lock_token'] ?? null),
            'paid_at_gmt' => $this->nullableString($data['paid_at_gmt'] ?? null),
            'canceled_at_gmt' => $this->nullableString($data['canceled_at_gmt'] ?? null),
            'expires_at_gmt' => $this->nullableString($data['expires_at_gmt'] ?? null),
            'config' => $this->encodeArray($data['config'] ?? []),
            'created_at_gmt' => (string) ($data['created_at_gmt'] ?? $now),
            'updated_at_gmt' => (string) ($data['updated_at_gmt'] ?? $now),
        ];
    }

    /**
     * @return list<string>
     */
    private static function integerColumns(): array
    {
        return [
            'id',
            'customer_id',
            'user_id',
            'deposit_order_id',
            'balance_order_id',
            'fluentcart_subscription_id',
            'native_renewal_order_id',
            'product_id',
            'variation_id',
            'product_total',
            'deposit_amount',
            'balance_amount',
            'tax_amount',
            'shipping_amount',
            'fee_amount',
            'deposit_transaction_id',
            'balance_transaction_id',
            'attempt_count',
        ];
    }

    /**
     * @return list<string>
     */
    private function updatableColumns(): array
    {
        return [
            'status',
            'balance_order_id',
            'fluentcart_subscription_id',
            'native_renewal_order_id',
            'collection_engine',
            'collection_mode',
            'native_subscription_uuid',
            'native_subscription_status',
            'deposit_transaction_id',
            'balance_transaction_id',
            'attempt_count',
            'due_at_gmt',
            'due_at_local',
            'due_timezone',
            'next_retry_at_gmt',
            'locked_at_gmt',
            'lock_token',
            'paid_at_gmt',
            'canceled_at_gmt',
            'expires_at_gmt',
            'config',
        ];
    }

    private function encodeArray(mixed $value): ?string
    {
        return is_array($value) && $value !== [] ? Json::encodeArray($value) : null;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function uuid(): string
    {
        if (function_exists('wp_generate_uuid4')) {
            return wp_generate_uuid4();
        }

        return bin2hex(random_bytes(16));
    }
}
