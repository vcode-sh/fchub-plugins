<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\ProductModel\CapacityPolicy;
use FChubPaymentPlans\Domain\ProductModel\DueDateRuleType;
use FChubPaymentPlans\Domain\ProductModel\LatePurchasePolicy;
use FChubPaymentPlans\Domain\ProductModel\ProductKind;

final class PlanConfigValidator
{
    private const MAX_PAYMENT_LINK_TTL_DAYS = 365;
    private const REQUIRED_TEXT_FIELDS = ['label', 'checkout_disclosure'];

    /**
     * @param array<string, mixed> $input
     */
    public function validate(array $input, ?int $productTotalMinor = null): PlanConfigValidationResult
    {
        $config = PlanConfig::fromArray($input);
        $errors = [];

        $this->validateEnums($config, $errors);
        $this->validateDates($config, $errors);
        $this->validateAmounts($config, $productTotalMinor, $errors);
        $this->validateEngines($config, $errors);
        $this->validateTexts($config, $errors);

        return new PlanConfigValidationResult($config, $errors);
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateEnums(PlanConfig $config, array &$errors): void
    {
        if (ProductKind::fromSlug($config->string('plan_kind')) === null) {
            $errors[] = $this->error('invalid_plan_kind', 'plan_kind', 'Plan kind must be a supported payment-plan product kind.');
        }

        if (DueDateRuleType::fromSlug($config->string('due_rule_type')) === null) {
            $errors[] = $this->error('invalid_due_rule_type', 'due_rule_type', 'Due-date rule type must be supported.');
        }

        if (LatePurchasePolicy::fromSlug($config->string('late_purchase_policy')) === null) {
            $errors[] = $this->error('invalid_late_purchase_policy', 'late_purchase_policy', 'Late-purchase policy must be supported.');
        }

        if (CapacityPolicy::fromSlug($config->string('capacity_policy')) === null) {
            $errors[] = $this->error('invalid_capacity_policy', 'capacity_policy', 'Capacity policy must be supported.');
        }

        if (CollectionMode::fromSlug($config->string('collection_mode')) === null) {
            $errors[] = $this->error('invalid_collection_mode', 'collection_mode', 'Collection mode must be supported.');
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateDates(PlanConfig $config, array &$errors): void
    {
        $timezone = $this->timezoneName($config->string('timezone'));

        if ($timezone === null) {
            $errors[] = $this->error('invalid_timezone', 'timezone', 'Timezone must be "site" or a valid PHP timezone identifier.');
        }

        if (! $config->enabled()) {
            return;
        }

        match (DueDateRuleType::fromSlug($config->string('due_rule_type'))) {
            DueDateRuleType::FixedDate => $this->validateFixedDueDate($config, $timezone ?? 'UTC', $errors),
            DueDateRuleType::DaysBeforeEvent => $this->validateEventOffset($config, $errors),
            DueDateRuleType::DaysAfterPurchase => $this->validateRelativeDays($config, $errors),
            default => null,
        };
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateFixedDueDate(PlanConfig $config, string $timezone, array &$errors): void
    {
        if (! $this->validLocalDate($config->string('due_date'), $timezone)) {
            $errors[] = $this->error('invalid_due_date', 'due_date', 'Fixed due date must be a valid local date.');
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateEventOffset(PlanConfig $config, array &$errors): void
    {
        if ($config->int('days_before_event') < 0) {
            $errors[] = $this->error('invalid_days_before_event', 'days_before_event', 'Days before event must be zero or greater.');
        }

        $event = $config->eventSchedule();
        $timezone = $this->timezoneName($event->timezone());

        if ($timezone === null) {
            $errors[] = $this->error('invalid_event_timezone', 'event.timezone', 'Event timezone must be "site" or a valid PHP timezone identifier.');
            return;
        }

        if (! $event->hasStart() || ! $this->validLocalDateTime($event->startDate(), $event->startTime(), $timezone)) {
            $errors[] = $this->error('invalid_event_start', 'event.start_date', 'Event start date and time are required for event-based due rules.');
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateRelativeDays(PlanConfig $config, array &$errors): void
    {
        $days = $config->int('relative_days');
        if ($days < 1 || $days > 365) {
            $errors[] = $this->error('invalid_relative_days', 'relative_days', 'Relative days after purchase must be between 1 and 365.');
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateAmounts(PlanConfig $config, ?int $productTotalMinor, array &$errors): void
    {
        if (! $config->enabled()) {
            return;
        }

        if (! in_array($config->string('deposit_type'), ['fixed', 'percent'], true)) {
            $errors[] = $this->error('invalid_deposit_type', 'deposit_type', 'Deposit type must be fixed or percent.');
        }

        if ($config->string('deposit_type') === 'fixed' && $config->int('deposit_amount') <= 0) {
            $errors[] = $this->error('deposit_required', 'deposit_amount', 'Fixed deposit amount must be greater than zero.');
        }

        if ($config->string('deposit_type') === 'percent' && ($config->int('deposit_percent') <= 0 || $config->int('deposit_percent') >= 100)) {
            $errors[] = $this->error('invalid_deposit_percent', 'deposit_percent', 'Deposit percent must be between 1 and 99.');
        }

        if (! in_array($config->string('balance_type'), ['remaining', 'fixed'], true)) {
            $errors[] = $this->error('invalid_balance_type', 'balance_type', 'Balance type must be remaining or fixed.');
        }

        if ($config->string('balance_type') === 'fixed' && $config->int('balance_amount') <= 0) {
            $errors[] = $this->error('balance_required', 'balance_amount', 'Fixed balance amount must be greater than zero.');
        }

        if ($productTotalMinor !== null) {
            $this->validateAgainstProductTotal($config, $productTotalMinor, $errors);
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateAgainstProductTotal(PlanConfig $config, int $productTotalMinor, array &$errors): void
    {
        if ($productTotalMinor <= 0) {
            $errors[] = $this->error('invalid_product_total', 'product_total', 'Product total must be greater than zero.');
            return;
        }

        $deposit = $config->string('deposit_type') === 'fixed'
            ? $config->int('deposit_amount')
            : intdiv($productTotalMinor * $config->int('deposit_percent'), 100);
        $balance = $config->string('balance_type') === 'fixed' ? $config->int('balance_amount') : $productTotalMinor - $deposit;

        if ($deposit >= $productTotalMinor) {
            $errors[] = $this->error('deposit_exceeds_total', 'deposit_amount', 'Deposit must be lower than the product total.');
        }

        if ($balance <= 0) {
            $errors[] = $this->error('balance_not_positive', 'balance_amount', 'Balance must be greater than zero.');
        }

        if ($config->string('balance_type') === 'fixed' && $deposit + $balance > $productTotalMinor) {
            $errors[] = $this->error('plan_amounts_exceed_total', 'balance_amount', 'Fixed deposit plus fixed balance must not exceed the product total.');
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateEngines(PlanConfig $config, array &$errors): void
    {
        if ($config->string('automatic_engine') !== 'fluentcart_subscription') {
            $errors[] = $this->error('invalid_automatic_engine', 'automatic_engine', 'Automatic collection uses FluentCart subscriptions in V1.');
        }

        if ($config->string('manual_engine') !== 'fluentcart_payment_link') {
            $errors[] = $this->error('invalid_manual_engine', 'manual_engine', 'Manual collection uses FluentCart payment links in V1.');
        }

        if ($config->int('native_bill_times') !== 1) {
            $errors[] = $this->error('invalid_native_bill_times', 'native_bill_times', 'Native automatic collection must bill exactly once in V1.');
        }

        if ($config->int('payment_link_ttl_days') <= 0 || $config->int('payment_link_ttl_days') > self::MAX_PAYMENT_LINK_TTL_DAYS) {
            $errors[] = $this->error('invalid_payment_link_ttl', 'payment_link_ttl_days', 'Payment link TTL must be between 1 and 365 days.');
        }
    }

    /**
     * @param list<PlanConfigValidationError> $errors
     */
    private function validateTexts(PlanConfig $config, array &$errors): void
    {
        $defaultLocale = $config->defaultLocale();

        if (! $this->validLocale($defaultLocale)) {
            $errors[] = $this->error('invalid_default_locale', 'texts.default_locale', 'Default locale must be a valid locale key.');
        }

        foreach ($config->texts() as $field => $variants) {
            if ($field === 'default_locale') {
                continue;
            }

            if (! is_array($variants)) {
                $errors[] = $this->error('invalid_text_variants', 'texts.' . $field, 'Text variants must be stored as locale-keyed maps.');
                continue;
            }

            foreach ($variants as $locale => $text) {
                if (! is_string($locale) || ! $this->validLocale($locale)) {
                    $errors[] = $this->error('invalid_text_locale', 'texts.' . $field, 'Text variant locales must use valid locale keys.');
                }

                if (! is_scalar($text)) {
                    $errors[] = $this->error('invalid_text_value', 'texts.' . $field . '.' . (string) $locale, 'Text variant values must be strings.');
                }
            }
        }

        if (! $config->enabled()) {
            return;
        }

        foreach (self::REQUIRED_TEXT_FIELDS as $field) {
            if (($config->textVariants($field)[$defaultLocale] ?? '') === '') {
                $errors[] = $this->error(
                    'required_text_missing',
                    'texts.' . $field . '.' . $defaultLocale,
                    'Required buyer-facing text must exist in the default locale.',
                );
            }
        }

        $requiresConsent = $config->collectionMode() !== CollectionMode::ManualOnly;

        if ($requiresConsent && ($config->textVariants('consent_text')[$defaultLocale] ?? '') === '') {
            $errors[] = $this->error(
                'consent_text_required',
                'texts.consent_text.' . $defaultLocale,
                'Consent text is required for automatic collection modes.',
            );
        }
    }

    private function validLocalDateTime(string $date, string $time, string $timezone): bool
    {
        if ($date === '') {
            return false;
        }

        $time = $this->normalizeTime($time);

        if ($time === null) {
            return false;
        }

        $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $time, new DateTimeZone($timezone));

        return $dateTime instanceof DateTimeImmutable && $dateTime->format('Y-m-d H:i:s') === $date . ' ' . $time;
    }

    private function validLocalDate(string $date, string $timezone): bool
    {
        if ($date === '') {
            return false;
        }

        $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone($timezone));

        return $dateTime instanceof DateTimeImmutable && $dateTime->format('Y-m-d') === $date;
    }

    private function timezoneName(string $timezone): ?string
    {
        if ($timezone === '' || $timezone === 'site') {
            return 'UTC';
        }

        $normalized = $this->normalizeUtcOffset($timezone);

        try {
            return (new DateTimeZone($normalized))->getName();
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeUtcOffset(string $timezone): string
    {
        if (preg_match('/^UTC([+-])(\d{1,2})(?::?(\d{2})|\.(\d+))?$/i', $timezone, $matches) !== 1) {
            return $timezone;
        }

        $sign = $matches[1];
        $hours = (int) $matches[2];
        $minutes = 0;

        if (isset($matches[3]) && $matches[3] !== '') {
            $minutes = (int) $matches[3];
        } elseif (isset($matches[4])) {
            $minutes = (int) round((float) ('0.' . $matches[4]) * 60);
        }

        return sprintf('%s%02d:%02d', $sign, $hours, $minutes);
    }

    private function normalizeTime(string $time): ?string
    {
        if (preg_match('/^\d{2}:\d{2}$/', $time) === 1) {
            return $time . ':00';
        }

        return preg_match('/^\d{2}:\d{2}:\d{2}$/', $time) === 1 ? $time : null;
    }

    private function validLocale(string $locale): bool
    {
        return preg_match('/^[a-z]{2,3}(?:_[A-Z]{2})?(?:_[A-Za-z0-9]+)?$/', $locale) === 1;
    }

    private function error(string $code, string $path, string $message): PlanConfigValidationError
    {
        return new PlanConfigValidationError($code, $path, $message);
    }
}
