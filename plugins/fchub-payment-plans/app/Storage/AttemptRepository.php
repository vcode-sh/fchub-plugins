<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

use FChubPaymentPlans\Support\Json;

final class AttemptRepository
{
    public function __construct(private readonly \wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        $scheduleId = (int) ($data['schedule_id'] ?? 0);
        $attemptNo = (int) ($data['attempt_no'] ?? 0);

        if ($scheduleId <= 0 || $attemptNo <= 0) {
            throw new \InvalidArgumentException('A schedule ID and attempt number are required.');
        }

        $existing = $this->findByScheduleAndAttemptNo($scheduleId, $attemptNo);
        if ($existing !== null) {
            return (int) $existing['id'];
        }

        try {
            $id = Sql::insert($this->wpdb, $this->table(), $this->normalise($data));
        } catch (\RuntimeException $exception) {
            $existing = $this->findByScheduleAndAttemptNo($scheduleId, $attemptNo);
            if ($existing !== null) {
                return (int) $existing['id'];
            }

            throw $exception;
        }

        return $id > 0 ? $id : (int) ($this->findByScheduleAndAttemptNo($scheduleId, $attemptNo)['id'] ?? 0);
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

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByScheduleAndAttemptNo(int $scheduleId, int $attemptNo): ?array
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE schedule_id = %d AND attempt_no = %d LIMIT 1",
            $scheduleId,
            $attemptNo,
        ), Sql::arrayMode());

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForSchedule(int $scheduleId): array
    {
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE schedule_id = %d ORDER BY attempt_no ASC",
            $scheduleId,
        ), Sql::arrayMode());

        return array_values(array_map(
            fn (array $row): array => $this->hydrate($row),
            array_filter($rows, 'is_array'),
        ));
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): bool
    {
        $allowed = array_intersect_key($data, array_flip([
            'status',
            'gateway',
            'order_id',
            'transaction_id',
            'action_scheduler_id',
            'failure_code',
            'failure_message',
            'raw_ref',
            'started_at_gmt',
            'finished_at_gmt',
        ]));

        if ($allowed === []) {
            return true;
        }

        if (array_key_exists('raw_ref', $allowed)) {
            $allowed['raw_ref'] = is_array($allowed['raw_ref']) ? Json::encodeArray($allowed['raw_ref']) : $allowed['raw_ref'];
        }

        return Sql::update($this->wpdb, $this->table(), $allowed, ['id' => $id]);
    }

    public function table(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_attempts';
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function normalise(array $data): array
    {
        return [
            'schedule_id' => (int) $data['schedule_id'],
            'attempt_no' => (int) $data['attempt_no'],
            'mode' => (string) ($data['mode'] ?? 'manual'),
            'status' => (string) ($data['status'] ?? 'pending'),
            'gateway' => $this->nullableString($data['gateway'] ?? null),
            'order_id' => $this->nullableInt($data['order_id'] ?? null),
            'transaction_id' => $this->nullableInt($data['transaction_id'] ?? null),
            'action_scheduler_id' => $this->nullableInt($data['action_scheduler_id'] ?? null),
            'amount' => (int) ($data['amount'] ?? 0),
            'currency' => (string) ($data['currency'] ?? 'USD'),
            'failure_code' => $this->nullableString($data['failure_code'] ?? null),
            'failure_message' => $this->nullableString($data['failure_message'] ?? null),
            'raw_ref' => $this->encodeArray($data['raw_ref'] ?? []),
            'started_at_gmt' => $this->nullableString($data['started_at_gmt'] ?? null),
            'finished_at_gmt' => $this->nullableString($data['finished_at_gmt'] ?? null),
            'created_at_gmt' => (string) ($data['created_at_gmt'] ?? gmdate('Y-m-d H:i:s')),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        foreach (['id', 'schedule_id', 'attempt_no', 'order_id', 'transaction_id', 'action_scheduler_id', 'amount'] as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int) $row[$column];
            }
        }

        $row['raw_ref'] = Json::decodeArray($row['raw_ref'] ?? []);

        return $row;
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
}
