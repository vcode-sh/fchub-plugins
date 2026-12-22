<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\ProductModel;

final readonly class DueDateRule
{
    private function __construct(
        private DueDateRuleType $type,
        private string $fixedDate,
        private string $fixedTime,
        private int $daysBeforeEvent,
        private int $relativeDays,
    ) {
    }

    public static function forFixedDate(string $date, string $time = ''): self
    {
        return new self(DueDateRuleType::FixedDate, trim($date), trim($time), 0, 0);
    }

    public static function forDaysBeforeEvent(int $days): self
    {
        return new self(DueDateRuleType::DaysBeforeEvent, '', '09:00', max(0, $days), 0);
    }

    public static function forDaysAfterPurchase(int $days): self
    {
        return new self(DueDateRuleType::DaysAfterPurchase, '', '09:00', 0, max(0, $days));
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $type = DueDateRuleType::fromSlug(self::stringValue($data['due_rule_type'] ?? 'fixed_date')) ?? DueDateRuleType::FixedDate;

        return match ($type) {
            DueDateRuleType::FixedDate => self::forFixedDate(
                self::stringValue($data['due_date'] ?? ''),
                self::stringValue($data['due_time'] ?? ''),
            ),
            DueDateRuleType::DaysBeforeEvent => self::forDaysBeforeEvent(self::intValue($data['days_before_event'] ?? 30)),
            DueDateRuleType::DaysAfterPurchase => self::forDaysAfterPurchase(self::intValue($data['relative_days'] ?? 30)),
        };
    }

    public function type(): DueDateRuleType
    {
        return $this->type;
    }

    public function fixedDateValue(): string
    {
        return $this->fixedDate;
    }

    public function fixedTimeValue(): string
    {
        return $this->fixedTime;
    }

    public function daysBeforeEvent(): int
    {
        return $this->daysBeforeEvent;
    }

    public function relativeDays(): int
    {
        return $this->relativeDays;
    }

    public function valueForSnapshot(): string
    {
        return match ($this->type) {
            DueDateRuleType::FixedDate => $this->fixedDate,
            DueDateRuleType::DaysBeforeEvent => (string) $this->daysBeforeEvent,
            DueDateRuleType::DaysAfterPurchase => (string) $this->relativeDays,
        };
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
