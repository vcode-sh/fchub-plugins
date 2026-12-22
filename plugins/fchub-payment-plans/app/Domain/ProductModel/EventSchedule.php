<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

final readonly class EventSchedule
{
    public function __construct(
        private string $startDate = '',
        private string $startTime = '',
        private string $endDate = '',
        private string $endTime = '',
        private string $timezone = 'site',
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            self::stringValue($data['start_date'] ?? ''),
            self::stringValue($data['start_time'] ?? ''),
            self::stringValue($data['end_date'] ?? ''),
            self::stringValue($data['end_time'] ?? ''),
            self::stringValue($data['timezone'] ?? 'site') ?: 'site',
        );
    }

    public function hasStart(): bool
    {
        return $this->startDate !== '';
    }

    public function startDate(): string
    {
        return $this->startDate;
    }

    public function startTime(): string
    {
        return $this->startTime;
    }

    public function endDate(): string
    {
        return $this->endDate;
    }

    public function endTime(): string
    {
        return $this->endTime;
    }

    public function timezone(): string
    {
        return $this->timezone;
    }

    /**
     * @return array{start_date: string, start_time: string, end_date: string, end_time: string, timezone: string}
     */
    public function toArray(): array
    {
        return [
            'start_date' => $this->startDate,
            'start_time' => $this->startTime,
            'end_date' => $this->endDate,
            'end_time' => $this->endTime,
            'timezone' => $this->timezone,
        ];
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
