<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

final readonly class ScheduleCreationPayload
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private array $data)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    public function status(): ScheduleStatus
    {
        return ScheduleStatus::fromSlug((string) ($this->data['status'] ?? '')) ?? ScheduleStatus::Pending;
    }

    public function idempotencyKey(): string
    {
        $config = $this->data['config'] ?? [];

        if (! is_array($config)) {
            return '';
        }

        $idempotency = $config['idempotency'] ?? [];

        return is_array($idempotency) && is_scalar($idempotency['key'] ?? null)
            ? (string) $idempotency['key']
            : '';
    }
}
