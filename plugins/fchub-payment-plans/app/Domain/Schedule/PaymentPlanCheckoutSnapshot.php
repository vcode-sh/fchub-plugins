<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

final readonly class PaymentPlanCheckoutSnapshot
{
    /**
     * @param array<string, mixed> $data
     */
    private function __construct(private array $data)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->data;
    }

    public function version(): int
    {
        return $this->intPath(['version']) ?: 1;
    }

    public function productId(): int
    {
        return $this->intPath(['product_id']);
    }

    public function variationId(): int
    {
        return $this->intPath(['variation_id']);
    }

    public function originalQuantity(): int
    {
        return max(1, $this->intPath(['original_quantity']) ?: 1);
    }

    public function planKind(): string
    {
        return $this->firstString([
            ['plan_kind'],
            ['product_profile', 'plan_kind'],
            ['config_snapshot', 'plan_kind'],
            ['config', 'plan_kind'],
        ]) ?: 'deposit';
    }

    public function dueRuleType(): string
    {
        return $this->firstString([
            ['due_rule_type'],
            ['due_rule', 'type'],
            ['product_profile', 'due_rule_type'],
            ['config_snapshot', 'due_rule_type'],
            ['config', 'due_rule_type'],
        ]) ?: 'fixed_date';
    }

    public function dueRuleValue(): ?string
    {
        $value = $this->firstString([
            ['due_rule_value'],
            ['due_rule', 'value'],
            ['product_profile', 'due_rule_value'],
            ['config_snapshot', 'due_rule_value'],
            ['config', 'due_rule_value'],
        ]);

        if ($value !== '') {
            return $this->dueRuleType() === 'fixed_date' ? $this->dateOnly($value) : $value;
        }

        return match ($this->dueRuleType()) {
            'fixed_date' => $this->fixedDateRuleValue(),
            'days_before_event' => $this->nullableFirstString([
                ['days_before_event'],
                ['product_profile', 'days_before_event'],
                ['config_snapshot', 'days_before_event'],
                ['config', 'days_before_event'],
            ]),
            'days_after_purchase' => $this->nullableFirstString([
                ['relative_days'],
                ['product_profile', 'relative_days'],
                ['config_snapshot', 'relative_days'],
                ['config', 'relative_days'],
            ]),
            default => null,
        };
    }

    public function latePurchasePolicy(): string
    {
        return $this->firstString([
            ['late_purchase_policy'],
            ['late_purchase', 'policy'],
            ['product_profile', 'late_purchase_policy'],
            ['config_snapshot', 'late_purchase_policy'],
            ['config', 'late_purchase_policy'],
        ]) ?: 'pay_full_now';
    }

    public function capacityPolicy(): string
    {
        return $this->firstString([
            ['capacity_policy'],
            ['product_profile', 'capacity_policy'],
            ['config_snapshot', 'capacity_policy'],
            ['config', 'capacity_policy'],
        ]) ?: 'none';
    }

    public function currency(): string
    {
        $currency = strtoupper($this->firstString([['currency']]));

        return $currency !== '' ? $currency : 'USD';
    }

    public function productTotal(): int
    {
        return $this->intPath(['product_total']);
    }

    public function depositAmount(): int
    {
        return $this->intPath(['deposit_amount']);
    }

    public function balanceAmount(): int
    {
        return $this->intPath(['balance_amount']);
    }

    public function taxAmount(): int
    {
        return $this->intPath(['tax_amount']);
    }

    public function shippingAmount(): int
    {
        return $this->intPath(['shipping_amount']);
    }

    public function feeAmount(): int
    {
        return $this->intPath(['fee_amount']);
    }

    public function dueAtGmt(): string
    {
        return $this->firstString([['due_at_gmt']]);
    }

    public function dueAtLocal(): string
    {
        return $this->firstString([['due_at_local']]) ?: $this->dueAtGmt();
    }

    public function dueTimezone(): string
    {
        return $this->firstString([['due_timezone']]) ?: 'UTC';
    }

    public function collectionMode(): string
    {
        return $this->firstString([['collection_mode']]) ?: 'manual_only';
    }

    public function projectionMode(): string
    {
        return $this->firstString([['projection_mode']]) ?: 'manual_payment_link';
    }

    public function collectionEngine(): string
    {
        $engine = $this->firstString([
            ['collection_engine'],
            ['config_snapshot', 'collection_engine'],
            ['config', 'collection_engine'],
        ]);

        if ($engine !== '') {
            return $engine;
        }

        return $this->isNativeSubscriptionProjection() ? 'fluentcart_subscription' : 'native_payment_link';
    }

    public function paymentMethod(): ?string
    {
        return $this->nullableFirstString([['payment_method']]);
    }

    public function gatewaySupportsSubscriptions(): bool
    {
        return $this->boolPath(['gateway_supports_subscriptions']);
    }

    public function trialDays(): int
    {
        return max(0, $this->intPath(['trial_days']));
    }

    public function eventStartAtGmt(): ?string
    {
        return $this->nullableFirstString([
            ['event_start_at_gmt'],
            ['event', 'start_at_gmt'],
            ['event', 'start_gmt'],
            ['product_profile', 'event_start_at_gmt'],
            ['product_profile', 'event', 'start_at_gmt'],
            ['config_snapshot', 'event_start_at_gmt'],
            ['config_snapshot', 'event', 'start_at_gmt'],
            ['config', 'event_start_at_gmt'],
            ['config', 'event', 'start_at_gmt'],
        ]);
    }

    public function eventEndAtGmt(): ?string
    {
        return $this->nullableFirstString([
            ['event_end_at_gmt'],
            ['event', 'end_at_gmt'],
            ['event', 'end_gmt'],
            ['product_profile', 'event_end_at_gmt'],
            ['product_profile', 'event', 'end_at_gmt'],
            ['config_snapshot', 'event_end_at_gmt'],
            ['config_snapshot', 'event', 'end_at_gmt'],
            ['config', 'event_end_at_gmt'],
            ['config', 'event', 'end_at_gmt'],
        ]);
    }

    public function eventTimezone(): ?string
    {
        return $this->nullableFirstString([
            ['event_timezone'],
            ['event', 'timezone'],
            ['product_profile', 'event_timezone'],
            ['product_profile', 'event', 'timezone'],
            ['config_snapshot', 'event_timezone'],
            ['config_snapshot', 'event', 'timezone'],
            ['config', 'event_timezone'],
            ['config', 'event', 'timezone'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function eventSnapshot(): array
    {
        return $this->firstArray([
            ['event'],
            ['product_profile', 'event'],
            ['config_snapshot', 'event'],
            ['config', 'event'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function disclosureSnapshot(): array
    {
        return $this->arrayPath(['disclosure']);
    }

    /**
     * @return array<string, mixed>
     */
    public function consentSnapshot(): array
    {
        return $this->arrayPath(['consent']);
    }

    /**
     * @return array<string, mixed>
     */
    public function latePurchaseSnapshot(): array
    {
        return $this->arrayPath(['late_purchase']);
    }

    public function fingerprint(): string
    {
        return $this->firstString([['fingerprint']]);
    }

    public function capturedAtGmt(): string
    {
        return $this->firstString([
            ['captured_at_gmt'],
            ['consent', 'captured_at_gmt'],
        ]);
    }

    public function isNativeSubscriptionProjection(): bool
    {
        return $this->projectionMode() === 'native_subscription';
    }

    private function fixedDateRuleValue(): ?string
    {
        $date = $this->firstString([
            ['due_date'],
            ['product_profile', 'due_date'],
            ['config_snapshot', 'due_date'],
            ['config', 'due_date'],
        ]);
        if ($date === '') {
            return null;
        }

        return $this->dateOnly($date);
    }

    private function dateOnly(string $value): string
    {
        return preg_match('/^(\d{4}-\d{2}-\d{2})/', trim($value), $matches) === 1 ? $matches[1] : trim($value);
    }

    /**
     * @param list<list<string>> $paths
     */
    private function firstString(array $paths): string
    {
        foreach ($paths as $path) {
            $value = self::pathValue($this->data, $path);

            if (is_scalar($value)) {
                $string = trim((string) $value);

                if ($string !== '') {
                    return $string;
                }
            }
        }

        return '';
    }

    /**
     * @param list<list<string>> $paths
     */
    private function nullableFirstString(array $paths): ?string
    {
        $value = $this->firstString($paths);

        return $value === '' ? null : $value;
    }

    /**
     * @param list<list<string>> $paths
     * @return array<string, mixed>
     */
    private function firstArray(array $paths): array
    {
        foreach ($paths as $path) {
            $value = self::pathValue($this->data, $path);

            if (is_array($value)) {
                return $value;
            }
        }

        return [];
    }

    /**
     * @param list<string> $path
     */
    private function intPath(array $path): int
    {
        $value = self::pathValue($this->data, $path);

        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @param list<string> $path
     */
    private function boolPath(array $path): bool
    {
        $value = self::pathValue($this->data, $path);

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * @param list<string> $path
     * @return array<string, mixed>
     */
    private function arrayPath(array $path): array
    {
        $value = self::pathValue($this->data, $path);

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $path
     */
    private static function pathValue(array $data, array $path): mixed
    {
        $value = $data;

        foreach ($path as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }
}
