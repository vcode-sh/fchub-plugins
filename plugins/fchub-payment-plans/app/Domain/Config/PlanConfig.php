<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

use FChubPaymentPlans\Domain\ProductModel\CapacityPolicy;
use FChubPaymentPlans\Domain\ProductModel\DueDateRule;
use FChubPaymentPlans\Domain\ProductModel\EventSchedule;
use FChubPaymentPlans\Domain\ProductModel\LatePurchasePolicy;
use FChubPaymentPlans\Domain\ProductModel\ProductKind;

final readonly class PlanConfig
{
    /**
     * @param array<string, mixed> $values
     */
    private function __construct(private array $values)
    {
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function fromArray(array $input): self
    {
        return new self(self::normalize($input));
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'plan_kind' => ProductKind::Deposit->value,
            'label' => 'Deposit + balance',
            'description' => '',
            'due_rule_type' => 'fixed_date',
            'mode' => 'calendar_date',
            'due_date' => '',
            'due_time' => '',
            'days_before_event' => 30,
            'relative_days' => 30,
            'timezone' => 'site',
            'event' => ['start_date' => '', 'start_time' => '', 'end_date' => '', 'end_time' => '', 'timezone' => 'site'],
            'late_purchase_policy' => LatePurchasePolicy::PayFullNow->value,
            'capacity_policy' => CapacityPolicy::None->value,
            'deposit_type' => 'fixed',
            'deposit_amount' => 0,
            'deposit_percent' => 0,
            'balance_type' => 'remaining',
            'balance_amount' => 0,
            'collection_mode' => CollectionMode::PreferAuto->value,
            'automatic_engine' => 'fluentcart_subscription',
            'native_billing_interval' => 'monthly',
            'native_bill_times' => 1,
            'manual_engine' => 'fluentcart_payment_link',
            'allow_early_payment' => true,
            'send_balance_link_immediately' => false,
            'payment_link_ttl_days' => 30,
            'block_coupons' => true,
            'block_order_bumps' => true,
            'consent_text' => '',
            'consent_version' => 1,
            'checkout_disclosure' => '',
            'reminder_days_before' => [14, 7, 1],
            'overdue_days_after' => [1, 3, 7],
            'retry_days_after_failure' => [1, 3, 7],
            'variation_overrides' => [],
            'texts' => [
                'default_locale' => 'en_US',
                'label' => [],
                'description' => [],
                'checkout_disclosure' => [],
                'consent_text' => [],
                'reminder_subject' => [],
                'reminder_body' => [],
                'overdue_subject' => [],
                'overdue_body' => [],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        $values = self::mergeDefaults(self::defaults(), $input);
        $values['due_rule_type'] = self::normalizeDueRuleType($values);
        $values['texts'] = self::normalizeTexts($values);

        foreach (['enabled', 'allow_early_payment', 'send_balance_link_immediately', 'block_coupons', 'block_order_bumps'] as $key) {
            $values[$key] = self::normalizeBoolean($values[$key]);
        }

        $integerKeys = [
            'days_before_event',
            'relative_days',
            'deposit_amount',
            'deposit_percent',
            'balance_amount',
            'native_bill_times',
            'payment_link_ttl_days',
            'consent_version',
        ];

        foreach ($integerKeys as $key) {
            $values[$key] = self::normalizeInteger($values[$key]);
        }

        foreach (['reminder_days_before', 'overdue_days_after', 'retry_days_after_failure'] as $key) {
            $values[$key] = self::normalizeIntegerList($values[$key]);
        }

        if (! is_array($values['event'])) {
            $values['event'] = self::defaults()['event'];
        }

        if (! is_array($values['variation_overrides'])) {
            $values['variation_overrides'] = [];
        }

        return $values;
    }

    public function enabled(): bool
    {
        return $this->bool('enabled');
    }

    public function productKind(): ProductKind
    {
        return ProductKind::fromSlug($this->string('plan_kind')) ?? ProductKind::Deposit;
    }

    public function dueDateRule(): DueDateRule
    {
        return DueDateRule::fromArray($this->values);
    }

    public function eventSchedule(): EventSchedule
    {
        $event = $this->values['event'];

        return EventSchedule::fromArray(is_array($event) ? $event : []);
    }

    public function latePurchasePolicy(): LatePurchasePolicy
    {
        return LatePurchasePolicy::fromSlug($this->string('late_purchase_policy')) ?? LatePurchasePolicy::PayFullNow;
    }

    public function capacityPolicy(): CapacityPolicy
    {
        return CapacityPolicy::fromSlug($this->string('capacity_policy')) ?? CapacityPolicy::None;
    }

    public function collectionMode(): CollectionMode
    {
        return CollectionMode::fromSlug($this->string('collection_mode')) ?? CollectionMode::PreferAuto;
    }

    public function defaultLocale(): string
    {
        $texts = $this->texts();

        return is_scalar($texts['default_locale'] ?? null) ? (string) $texts['default_locale'] : 'en_US';
    }

    /**
     * @return array<string, mixed>
     */
    public function texts(): array
    {
        return is_array($this->values['texts'] ?? null) ? $this->values['texts'] : [];
    }

    /**
     * @return array<string, string>
     */
    public function textVariants(string $field): array
    {
        $texts = $this->texts();
        $variants = $texts[$field] ?? [];

        if (! is_array($variants)) {
            return [];
        }

        $normalized = [];

        foreach ($variants as $locale => $text) {
            if (is_scalar($text) && trim((string) $text) !== '') {
                $normalized[(string) $locale] = trim((string) $text);
            }
        }

        return $normalized;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function variationOverrides(): array
    {
        $overrides = [];
        $raw = $this->values['variation_overrides'] ?? [];

        if (! is_array($raw)) {
            return [];
        }

        foreach ($raw as $variationId => $override) {
            if (is_numeric($variationId) && is_array($override)) {
                $overrides[(int) $variationId] = $override;
            }
        }

        return $overrides;
    }

    public function string(string $key): string
    {
        $value = $this->values[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function int(string $key): int
    {
        $value = $this->values[$key] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }

    public function bool(string $key): bool
    {
        return ($this->values[$key] ?? false) === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function mergeDefaults(array $defaults, array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key])) {
                if (array_is_list($defaults[$key]) && $defaults[$key] !== []) {
                    $defaults[$key] = $value;
                    continue;
                }

                $defaults[$key] = self::mergeDefaults($defaults[$key], $value);
                continue;
            }

            $defaults[$key] = $value;
        }

        return $defaults;
    }

    /**
     * @param array<string, mixed> $values
     */
    private static function normalizeDueRuleType(array $values): mixed
    {
        $type = $values['due_rule_type'] ?? '';

        if (is_scalar($type) && trim((string) $type) !== '') {
            return trim((string) $type);
        }

        return match ((string) ($values['mode'] ?? '')) {
            'calendar_date' => 'fixed_date',
            'event_offset' => 'days_before_event',
            'relative_days' => 'days_after_purchase',
            default => $type,
        };
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function normalizeTexts(array $values): array
    {
        $texts = is_array($values['texts'] ?? null) ? $values['texts'] : self::defaults()['texts'];
        $defaultLocale = is_scalar($texts['default_locale'] ?? null) ? trim((string) $texts['default_locale']) : 'en_US';
        $texts['default_locale'] = $defaultLocale !== '' ? $defaultLocale : 'en_US';

        foreach (['label', 'description', 'checkout_disclosure', 'consent_text'] as $field) {
            $variants = is_array($texts[$field] ?? null) ? $texts[$field] : [];
            $scalar = $values[$field] ?? '';

            if (is_scalar($scalar) && trim((string) $scalar) !== '' && empty($variants[$texts['default_locale']])) {
                $variants[$texts['default_locale']] = trim((string) $scalar);
            }

            $texts[$field] = $variants;
        }

        return $texts;
    }

    private static function normalizeBoolean(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value;
        }

        if (in_array($value, [1, '1', 'yes', 'true', 'on'], true)) {
            return true;
        }

        if (in_array($value, [0, '0', 'no', 'false', 'off'], true)) {
            return false;
        }

        return $value;
    }

    private static function normalizeInteger(mixed $value): mixed
    {
        return is_numeric($value) ? (int) $value : $value;
    }

    /**
     * @return list<int>
     */
    private static function normalizeIntegerList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $normalized = [];

        foreach ($value as $item) {
            if (is_numeric($item)) {
                $normalized[] = (int) $item;
            }
        }

        return $normalized;
    }
}
