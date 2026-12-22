<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Http\Requests;

use FChubPaymentPlans\Domain\Config\PlanConfig;

final class ProductPlanConfigRequest
{
    /** @var list<string> */
    private const PLAN_KINDS = ['deposit', 'event', 'trip', 'course', 'booking'];

    /** @var list<string> */
    private const DUE_RULE_TYPES = ['fixed_date', 'days_after_purchase'];

    /** @var list<string> */
    private const LATE_PURCHASE_POLICIES = ['pay_full_now', 'block_checkout', 'deposit_with_immediate_balance_link'];

    /** @var list<string> */
    private const CAPACITY_POLICIES = ['none', 'use_fluentcart_stock', 'manual_note'];

    /** @var list<string> */
    private const DEPOSIT_TYPES = ['fixed', 'percent'];

    /** @var list<string> */
    private const BALANCE_MODES = ['remaining', 'fixed'];

    /** @var list<string> */
    private const COLLECTION_MODES = ['manual_only', 'prefer_auto', 'require_auto'];

    private const DEFAULT_CHECKOUT_DISCLOSURE = 'Pay a deposit today. The remaining balance is due later according to this product\'s payment plan.';

    private const DEFAULT_CONSENT_TEXT =
        'I authorise the remaining balance to be collected automatically on the balance due date when my selected payment method supports it.';

    private const DEFAULT_DEPOSIT_PERCENT = 50;

    /**
     * @param array<string, mixed> $payload
     * @return array{config: array<string, mixed>, fields: array<string, string>}
     */
    public function normalize(array $payload): array
    {
        $config = $this->withRestAliases(PlanConfig::fromArray($this->canonicalPayload($payload))->toArray());

        return [
            'config' => $config,
            'fields' => $this->validate($config, $payload),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function canonicalPayload(array $payload): array
    {
        $siteTimezone = wp_timezone_string();
        $dueRuleType = $this->choice($payload['due_rule_type'] ?? 'fixed_date', self::DUE_RULE_TYPES, 'fixed_date');

        $depositType = $this->choice($payload['deposit_type'] ?? 'fixed', self::DEPOSIT_TYPES, 'fixed');

        return array_merge([
            'enabled' => $this->bool($payload['enabled'] ?? false),
            'plan_kind' => $this->choice($payload['plan_kind'] ?? $payload['product_kind'] ?? 'deposit', self::PLAN_KINDS, 'deposit'),
            'label' => $this->planLabel($payload['plan_label'] ?? $payload['label'] ?? ''),
            'description' => $this->textarea($payload['description'] ?? ''),
            'due_rule_type' => $dueRuleType,
            'timezone' => $siteTimezone,
            'late_purchase_policy' => $this->choice(
                $payload['late_purchase_policy'] ?? 'pay_full_now',
                self::LATE_PURCHASE_POLICIES,
                'pay_full_now',
            ),
            'capacity_policy' => $this->choice($payload['capacity_policy'] ?? 'none', self::CAPACITY_POLICIES, 'none'),
            'deposit_type' => $depositType,
            'deposit_amount' => $this->moneyMinor($payload['deposit_amount_major'] ?? null, $payload['deposit_amount'] ?? 0),
            'deposit_percent' => $this->depositPercent($payload['deposit_percent'] ?? ($depositType === 'percent' ? self::DEFAULT_DEPOSIT_PERCENT : 0)),
            'balance_type' => $this->choice($payload['balance_mode'] ?? $payload['balance_type'] ?? 'remaining', self::BALANCE_MODES, 'remaining'),
            'balance_amount' => $this->moneyMinor(
                $payload['fixed_balance_amount_major'] ?? $payload['balance_amount_major'] ?? null,
                $payload['fixed_balance_amount'] ?? $payload['balance_amount'] ?? 0,
            ),
            'collection_mode' => $this->choice($payload['collection_mode'] ?? 'manual_only', self::COLLECTION_MODES, 'manual_only'),
            'automatic_engine' => 'fluentcart_subscription',
            'native_bill_times' => 1,
            'manual_engine' => 'fluentcart_payment_link',
            'allow_early_payment' => $this->bool($payload['allow_early_payment'] ?? true),
            'send_balance_link_immediately' => $this->bool($payload['send_balance_link_immediately'] ?? false),
            'payment_link_ttl_days' => $this->positiveInt($payload['payment_link_ttl_days'] ?? 30, 30),
            'reminder_days_before' => $this->dayListWithDefault(
                $payload,
                ['reminder_days', 'reminder_days_before'],
                PlanConfig::defaults()['reminder_days_before'],
            ),
            'overdue_days_after' => $this->dayListWithDefault(
                $payload,
                ['overdue_days', 'overdue_days_after'],
                PlanConfig::defaults()['overdue_days_after'],
            ),
            'retry_days_after_failure' => $this->dayListWithDefault(
                $payload,
                ['retry_days', 'retry_days_after_failure'],
                PlanConfig::defaults()['retry_days_after_failure'],
            ),
            'consent_text' => $this->textareaWithDefault(
                $payload['customer_consent_text'] ?? $payload['consent_text'] ?? '',
                self::DEFAULT_CONSENT_TEXT,
            ),
            'checkout_disclosure' => $this->textareaWithDefault($payload['checkout_disclosure'] ?? '', self::DEFAULT_CHECKOUT_DISCLOSURE),
            'texts' => $this->texts($payload),
            'variation_overrides' => is_array($payload['variation_overrides'] ?? null) ? $payload['variation_overrides'] : [],
        ], $this->dueRulePayload($dueRuleType, $payload), [
            'event' => $this->eventPayload($siteTimezone),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function dueRulePayload(string $dueRuleType, array $payload): array
    {
        $ruleValue = $this->text($payload['due_rule_value'] ?? '');

        if ($dueRuleType === 'days_after_purchase') {
            return ['relative_days' => $this->nonNegativeInt($ruleValue !== '' ? $ruleValue : ($payload['relative_days'] ?? 0))];
        }

        [$date] = $this->dateTimeParts($ruleValue);
        $date = $date !== '' ? $date : $this->text($payload['due_date'] ?? '');

        return [
            'due_date' => $this->date($date),
            'due_time' => '',
        ];
    }

    /**
     * @return array{start_date: string, start_time: string, end_date: string, end_time: string, timezone: string}
     */
    private function eventPayload(string $siteTimezone): array
    {
        return [
            'start_date' => '',
            'start_time' => '',
            'end_date' => '',
            'end_time' => '',
            'timezone' => $siteTimezone,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultConfig(): array
    {
        return $this->normalize([])['config'];
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(): array
    {
        return [
            '$schema' => 'http://json-schema.org/draft-04/schema#',
            'title' => 'fchub-payment-plan-product-config',
            'type' => 'object',
            'properties' => [
                'enabled' => ['type' => 'boolean'],
                'plan_kind' => ['type' => 'string', 'enum' => self::PLAN_KINDS],
                'plan_label' => ['type' => 'string', 'maxLength' => 120],
                'label' => ['type' => 'string', 'maxLength' => 120],
                'due_rule_type' => ['type' => 'string', 'enum' => self::DUE_RULE_TYPES],
                'due_rule_value' => ['type' => ['string', 'integer']],
                'due_date' => ['type' => 'string'],
                'late_purchase_policy' => ['type' => 'string', 'enum' => self::LATE_PURCHASE_POLICIES],
                'capacity_policy' => ['type' => 'string', 'enum' => self::CAPACITY_POLICIES],
                'deposit_type' => ['type' => 'string', 'enum' => self::DEPOSIT_TYPES],
                'deposit_amount' => ['type' => 'integer', 'minimum' => 0],
                'deposit_amount_major' => ['type' => ['string', 'number']],
                'deposit_percent' => ['type' => 'number', 'minimum' => 1, 'maximum' => 99],
                'balance_mode' => ['type' => 'string', 'enum' => self::BALANCE_MODES],
                'balance_type' => ['type' => 'string', 'enum' => self::BALANCE_MODES],
                'fixed_balance_amount' => ['type' => 'integer', 'minimum' => 0],
                'fixed_balance_amount_major' => ['type' => ['string', 'number']],
                'balance_amount' => ['type' => 'integer', 'minimum' => 0],
                'balance_amount_major' => ['type' => ['string', 'number']],
                'collection_mode' => ['type' => 'string', 'enum' => self::COLLECTION_MODES],
                'allow_early_payment' => ['type' => 'boolean'],
                'send_balance_link_immediately' => ['type' => 'boolean'],
                'payment_link_ttl_days' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 365],
                'reminder_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                'overdue_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                'retry_days' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                'reminder_days_before' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                'overdue_days_after' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                'retry_days_after_failure' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 0]],
                'customer_consent_text' => ['type' => 'string'],
                'consent_text' => ['type' => 'string'],
                'checkout_disclosure' => ['type' => 'string'],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function validate(array $config, array $payload): array
    {
        $fields = $this->moneyPrecisionErrors($config, $payload);

        if ($config['enabled'] !== true) {
            return $fields;
        }

        if ($config['due_rule_value'] === '') {
            $fields['due_rule_value'] = 'A due rule value is required when the payment plan is enabled.';
        }

        if ($config['deposit_type'] === 'fixed' && $config['deposit_amount'] <= 0) {
            $fields['deposit_amount'] = 'The fixed deposit amount must be greater than zero.';
        }

        if ($config['deposit_type'] === 'percent' && ($config['deposit_percent'] <= 0 || $config['deposit_percent'] >= 100)) {
            $fields['deposit_percent'] = 'The deposit percentage must be between 1 and 99.';
        }

        if ($config['balance_mode'] === 'fixed' && $config['fixed_balance_amount'] <= 0) {
            $fields['fixed_balance_amount'] = 'The fixed balance amount must be greater than zero.';
        }

        if (in_array($config['collection_mode'], ['prefer_auto', 'require_auto'], true) && $config['customer_consent_text'] === '') {
            $fields['customer_consent_text'] = 'Consent text is required when automatic collection is enabled.';
        }

        if ($config['checkout_disclosure'] === '') {
            $fields['checkout_disclosure'] = 'Checkout disclosure is required when the payment plan is enabled.';
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $payload
     * @return array<string, string>
     */
    private function moneyPrecisionErrors(array $config, array $payload): array
    {
        $fields = [];
        $candidates = [];

        if (($config['deposit_type'] ?? 'fixed') === 'fixed') {
            $candidates['deposit_amount_major'] = 'deposit_amount';
            $candidates['deposit_amount'] = 'deposit_amount';
        }

        if (($config['balance_mode'] ?? 'remaining') === 'fixed') {
            $candidates['fixed_balance_amount_major'] = 'fixed_balance_amount';
            $candidates['balance_amount_major'] = 'fixed_balance_amount';
            $candidates['fixed_balance_amount'] = 'fixed_balance_amount';
            $candidates['balance_amount'] = 'fixed_balance_amount';
        }

        foreach ($candidates as $payloadKey => $fieldKey) {
            if (! array_key_exists($payloadKey, $payload) || ! $this->shouldValidateMoneyPrecision($payloadKey, $payload[$payloadKey])) {
                continue;
            }

            if (! $this->hasValidMoneyPrecision($payload[$payloadKey])) {
                $fields[$fieldKey] = 'Use at most two decimal places for currency amounts.';
            }
        }

        return $fields;
    }

    private function shouldValidateMoneyPrecision(string $payloadKey, mixed $value): bool
    {
        if (str_ends_with($payloadKey, '_major')) {
            return true;
        }

        return (is_string($value) && preg_match('/[,.]/', $value) === 1)
            || (is_float($value) && floor($value) !== $value);
    }

    private function hasValidMoneyPrecision(mixed $value): bool
    {
        if (is_numeric($value) && ! is_string($value)) {
            return abs(((float) $value * 100) - round((float) $value * 100)) < 0.000001;
        }

        if (! is_scalar($value)) {
            return false;
        }

        $cleaned = preg_replace('/[^\d,.\-]/', '', str_replace(' ', '', (string) $value));
        if (! is_string($cleaned) || $cleaned === '' || str_starts_with($cleaned, '-')) {
            return false;
        }

        $comma = strrpos($cleaned, ',');
        $dot = strrpos($cleaned, '.');
        $separator = max($comma === false ? -1 : $comma, $dot === false ? -1 : $dot);

        if ($separator < 0) {
            return preg_match('/\d/', $cleaned) === 1;
        }

        $suffix = preg_replace('/\D/', '', substr($cleaned, $separator + 1));

        return is_string($suffix) && strlen($suffix) <= 2;
    }

    private function bool(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param list<string> $allowed
     */
    private function choice(mixed $value, array $allowed, string $fallback): string
    {
        $key = sanitize_key((string) $value);

        return in_array($key, $allowed, true) ? $key : $fallback;
    }

    private function text(mixed $value): string
    {
        return sanitize_text_field((string) $value);
    }

    private function planLabel(mixed $value): string
    {
        $label = $this->text($value);

        return $label !== '' ? $label : PlanConfig::defaults()['label'];
    }

    private function textarea(mixed $value): string
    {
        return sanitize_textarea_field((string) $value);
    }

    private function textareaWithDefault(mixed $value, string $fallback): string
    {
        $text = $this->textarea($value);

        return $text !== '' ? $text : $fallback;
    }

    private function nonNegativeInt(mixed $value): int
    {
        return max(0, absint($value));
    }

    private function depositPercent(mixed $value): int
    {
        return max(0, absint($value));
    }

    private function moneyMinor(mixed $majorValue, mixed $minorFallback): int
    {
        if ($majorValue !== null && $majorValue !== '') {
            return $this->majorMoneyToMinor($majorValue);
        }

        if (is_string($minorFallback) && preg_match('/[,.]/', $minorFallback) === 1) {
            return $this->majorMoneyToMinor($minorFallback);
        }

        return $this->nonNegativeInt($minorFallback);
    }

    private function majorMoneyToMinor(mixed $value): int
    {
        if (is_numeric($value) && ! is_string($value)) {
            return max(0, (int) round((float) $value * 100));
        }

        if (! is_scalar($value)) {
            return 0;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return 0;
        }

        $cleaned = preg_replace('/[^\d,.\-]/', '', str_replace(' ', '', $raw));
        if (! is_string($cleaned) || $cleaned === '' || str_starts_with($cleaned, '-') || preg_match('/\d/', $cleaned) !== 1) {
            return 0;
        }

        $comma = strrpos($cleaned, ',');
        $dot = strrpos($cleaned, '.');
        $separator = max($comma === false ? -1 : $comma, $dot === false ? -1 : $dot);
        $wholeSource = $cleaned;
        $fraction = '00';

        if ($separator >= 0) {
            $suffix = preg_replace('/\D/', '', substr($cleaned, $separator + 1));
            if (is_string($suffix) && $suffix !== '' && strlen($suffix) <= 2) {
                $wholeSource = substr($cleaned, 0, $separator);
                $fraction = substr(str_pad($suffix, 2, '0'), 0, 2);
            }
        }

        $whole = preg_replace('/\D/', '', $wholeSource);
        $wholeMinor = is_string($whole) && $whole !== '' ? ((int) $whole) * 100 : 0;

        return max(0, $wholeMinor + (int) $fraction);
    }

    private function positiveInt(mixed $value, int $fallback): int
    {
        $integer = absint($value);

        return $integer > 0 ? $integer : $fallback;
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $keys
     * @param list<int> $default
     * @return list<int>
     */
    private function dayListWithDefault(array $payload, array $keys, array $default): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                return $this->intList($payload[$key]);
            }
        }

        return $default;
    }

    /**
     * @return list<int>
     */
    private function intList(mixed $value): array
    {
        if (is_array($value)) {
            $items = $value;
        } elseif (is_scalar($value) && trim((string) $value) !== '') {
            $items = explode(',', (string) $value);
        } else {
            return [];
        }

        $days = [];
        foreach ($items as $item) {
            if (! is_scalar($item)) {
                continue;
            }

            $trimmed = trim((string) $item);
            if ($trimmed === '' || ! is_numeric($trimmed)) {
                continue;
            }

            $day = (int) $trimmed;
            if ($day > 0) {
                $days[] = $day;
            }
        }

        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function dateTimeParts(string $value): array
    {
        $value = trim(str_replace('T', ' ', $value));

        if ($value === '') {
            return ['', ''];
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:\s+(\d{2}:\d{2}(?::\d{2})?))?$/', $value, $matches) === 1) {
            return [$matches[1], $matches[2] ?? ''];
        }

        return [$value, ''];
    }

    private function date(mixed $value): string
    {
        $date = $this->text($value);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : $date;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function texts(array $payload): array
    {
        $texts = is_array($payload['texts'] ?? null) ? $payload['texts'] : [];
        $texts['default_locale'] = is_scalar($texts['default_locale'] ?? null)
            ? $this->text($texts['default_locale'])
            : get_locale();

        return $texts;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function withRestAliases(array $config): array
    {
        $siteTimezone = wp_timezone_string();

        return array_merge($config, [
            'plan_label' => $this->text($config['label'] ?? ''),
            'due_rule_value' => $this->dueRuleValue($config),
            'due_timezone' => $siteTimezone,
            'balance_mode' => $this->text($config['balance_type'] ?? ''),
            'fixed_balance_amount' => (int) ($config['balance_amount'] ?? 0),
            'reminder_days' => is_array($config['reminder_days_before'] ?? null) ? $config['reminder_days_before'] : [],
            'overdue_days' => is_array($config['overdue_days_after'] ?? null) ? $config['overdue_days_after'] : [],
            'retry_days' => is_array($config['retry_days_after_failure'] ?? null) ? $config['retry_days_after_failure'] : [],
            'customer_consent_text' => $this->textarea($config['consent_text'] ?? ''),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function dueRuleValue(array $config): string
    {
        return match ($config['due_rule_type'] ?? 'fixed_date') {
            'days_after_purchase' => (string) ($config['relative_days'] ?? ''),
            default => $this->text($config['due_date'] ?? ''),
        };
    }
}
