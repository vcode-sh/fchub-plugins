<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

use FChubPaymentPlans\Support\Json;

final class EventRepository
{
    public function __construct(private readonly \wpdb $wpdb)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function record(
        ?int $scheduleId,
        string $eventType,
        string $message,
        array $context = [],
        string $severity = 'info',
        string $actorType = 'system',
        ?int $actorId = null,
    ): int {
        return Sql::insert($this->wpdb, $this->table(), [
            'schedule_id' => $scheduleId,
            'event_type' => $eventType,
            'severity' => $severity,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'message' => $message,
            'context' => $context === [] ? null : Json::encodeArray($context),
            'created_at_gmt' => gmdate('Y-m-d H:i:s'),
        ]);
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
     * @return list<array<string, mixed>>
     */
    public function listForSchedule(int $scheduleId, int $limit = 100): array
    {
        $rows = $this->wpdb->get_results($this->wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE schedule_id = %d ORDER BY created_at_gmt DESC, id DESC LIMIT %d",
            $scheduleId,
            max(1, $limit),
        ), Sql::arrayMode());

        return array_values(array_map(
            fn (array $row): array => $this->hydrate($row),
            array_filter($rows, 'is_array'),
        ));
    }

    public function table(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_events';
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        foreach (['id', 'schedule_id', 'actor_id'] as $column) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                $row[$column] = (int) $row[$column];
            }
        }

        $row['context'] = Json::decodeArray($row['context'] ?? []);

        return $row;
    }
}
