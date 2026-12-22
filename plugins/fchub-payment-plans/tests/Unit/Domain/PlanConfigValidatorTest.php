<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Domain;

use FChubPaymentPlans\Domain\Config\CollectionMode;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\Config\PlanConfigValidator;
use FChubPaymentPlans\Domain\ProductModel\DueDateRuleType;
use FChubPaymentPlans\Domain\ProductModel\ProductKind;

final class PlanConfigValidatorTest extends DomainTestCase
{
    public function testValidConfigNormalizesIntoTypedValueObjectsAndLegacyRelativeDays(): void
    {
        $result = (new PlanConfigValidator())->validate($this->validEnabledConfig(), 45000);

        self::assertTrue($result->valid(), implode(', ', $result->errorCodes()));
        self::assertTrue($result->config()->enabled());
        self::assertSame(ProductKind::Event, $result->config()->productKind());
        self::assertSame(DueDateRuleType::FixedDate, $result->config()->dueDateRule()->type());
        self::assertSame(CollectionMode::PreferAuto, $result->config()->collectionMode());

        $legacy = PlanConfig::fromArray($this->validEnabledConfig([
            'due_rule_type' => '',
            'mode' => 'relative_days',
            'relative_days' => '21',
        ]));
        self::assertSame(DueDateRuleType::DaysAfterPurchase, $legacy->dueDateRule()->type());
        self::assertSame(21, $legacy->dueDateRule()->relativeDays());
        self::assertFalse($result->config()->bool('send_balance_link_immediately'));
        self::assertFalse(PlanConfig::defaults()['send_balance_link_immediately']);

        $immediate = PlanConfig::fromArray($this->validEnabledConfig([
            'send_balance_link_immediately' => 'yes',
        ]));
        self::assertTrue($immediate->bool('send_balance_link_immediately'));
    }

    public function testAmountGuardsEnforcePositiveDepositPositiveBalanceAndTotalCeiling(): void
    {
        $validator = new PlanConfigValidator();

        // Fixed deposit == product total leaves zero balance -> rejected.
        $equalTotal = $validator->validate($this->validEnabledConfig([
            'deposit_type' => 'fixed',
            'deposit_amount' => 45000,
            'balance_type' => 'remaining',
        ]), 45000);
        self::assertFalse($equalTotal->valid());
        self::assertTrue($equalTotal->hasError('deposit_exceeds_total'));
        self::assertTrue($equalTotal->hasError('balance_not_positive'));

        // Fixed deposit + fixed balance > product total -> rejected.
        $fixedOverflow = $validator->validate($this->validEnabledConfig([
            'deposit_type' => 'fixed',
            'deposit_amount' => 25000,
            'balance_type' => 'fixed',
            'balance_amount' => 25000,
        ]), 45000);
        self::assertFalse($fixedOverflow->valid());
        self::assertTrue($fixedOverflow->hasError('plan_amounts_exceed_total'));

        // Exact split fixed deposit + fixed balance == product total -> valid.
        $exactSplit = $validator->validate($this->validEnabledConfig([
            'deposit_type' => 'fixed',
            'deposit_amount' => 20000,
            'balance_type' => 'fixed',
            'balance_amount' => 25000,
        ]), 45000);
        self::assertTrue($exactSplit->valid(), implode(', ', $exactSplit->errorCodes()));

        // Percent deposit boundaries: 0 and 100 fail; 1 and 99 succeed.
        foreach ([0, -5, 100, 150] as $invalidPercent) {
            $res = $validator->validate($this->validEnabledConfig([
                'deposit_type' => 'percent',
                'deposit_percent' => $invalidPercent,
            ]), 45000);
            self::assertTrue($res->hasError('invalid_deposit_percent'), "Percent {$invalidPercent} should fail.");
        }

        foreach ([1, 99] as $validPercent) {
            $res = $validator->validate($this->validEnabledConfig([
                'deposit_type' => 'percent',
                'deposit_percent' => $validPercent,
            ]), 45000);
            self::assertTrue($res->valid(), "Percent {$validPercent} should pass: " . implode(', ', $res->errorCodes()));
        }

        // Zero or negative product total rejected.
        $zeroProduct = $validator->validate($this->validEnabledConfig(), 0);
        self::assertTrue($zeroProduct->hasError('invalid_product_total'));

        // IEEE-754 integer precision: 29% of 100 = 29 (with fixed balance 71 => exact 100, not 28+72)
        // and 57% of 10000 = 5700 (with fixed balance 4300 => exact 10000).
        $ieee29 = $validator->validate($this->validEnabledConfig([
            'deposit_type' => 'percent',
            'deposit_percent' => 29,
            'balance_type' => 'fixed',
            'balance_amount' => 72,
        ]), 100);
        self::assertTrue($ieee29->hasError('plan_amounts_exceed_total'));

        $ieee57 = $validator->validate($this->validEnabledConfig([
            'deposit_type' => 'percent',
            'deposit_percent' => 57,
            'balance_type' => 'fixed',
            'balance_amount' => 4301,
        ]), 10000);
        self::assertTrue($ieee57->hasError('plan_amounts_exceed_total'));
    }

    public function testRelativeDaysAndPaymentLinkTtlEnforceOneToThreeHundredSixtyFiveBoundaries(): void
    {
        $validator = new PlanConfigValidator();

        foreach ([0, -1, 366] as $invalidDays) {
            $res = $validator->validate($this->validEnabledConfig([
                'due_rule_type' => 'days_after_purchase',
                'relative_days' => $invalidDays,
            ]), 45000);
            self::assertTrue($res->hasError('invalid_relative_days'), "relative_days={$invalidDays}");
        }

        foreach ([1, 365] as $validDays) {
            $res = $validator->validate($this->validEnabledConfig([
                'due_rule_type' => 'days_after_purchase',
                'relative_days' => $validDays,
            ]), 45000);
            self::assertTrue($res->valid(), "relative_days={$validDays}: " . implode(', ', $res->errorCodes()));
        }

        foreach ([0, -10, 366] as $invalidTtl) {
            $res = $validator->validate($this->validEnabledConfig([
                'payment_link_ttl_days' => $invalidTtl,
            ]), 45000);
            self::assertTrue($res->hasError('invalid_payment_link_ttl'), "ttl={$invalidTtl}");
        }

        foreach ([1, 365] as $validTtl) {
            $res = $validator->validate($this->validEnabledConfig([
                'payment_link_ttl_days' => $validTtl,
            ]), 45000);
            self::assertTrue($res->valid(), "ttl={$validTtl}: " . implode(', ', $res->errorCodes()));
        }
    }

    public function testRejectsInvalidEnumsEnginesBillTimesAndEventRuleInputs(): void
    {
        $validator = new PlanConfigValidator();

        $invalid = $validator->validate($this->validEnabledConfig([
            'plan_kind' => 'magic_hat',
            'due_rule_type' => 'days_before_event',
            'days_before_event' => -3,
            'event' => [
                'start_date' => '2026-02-29',
                'start_time' => '10:00',
                'timezone' => 'Invalid/Zone',
            ],
            'late_purchase_policy' => 'ignore_me',
            'capacity_policy' => 'infinite',
            'collection_mode' => 'telepathy',
            'automatic_engine' => 'custom_cron',
            'manual_engine' => 'carrier_pigeon',
            'native_bill_times' => 2,
        ]), 45000);

        self::assertFalse($invalid->valid());
        foreach (
            [
            'invalid_plan_kind',
            'invalid_late_purchase_policy',
            'invalid_capacity_policy',
            'invalid_collection_mode',
            'invalid_days_before_event',
            'invalid_event_timezone',
            'invalid_automatic_engine',
            'invalid_manual_engine',
            'invalid_native_bill_times',
            ] as $code
        ) {
            self::assertTrue($invalid->hasError($code), "Missing expected error code: {$code}");
        }
    }

    public function testConsentTextIsRequiredForAutomaticModesAndOptionalForManualOnly(): void
    {
        $validator = new PlanConfigValidator();

        $baseNoConsent = $this->validEnabledConfig();
        $baseNoConsent['texts'] = [
            'default_locale' => 'en_US',
            'label' => ['en_US' => 'Deposit + balance'],
            'checkout_disclosure' => ['en_US' => 'Pay deposit today.'],
            'consent_text' => [],
        ];

        foreach (['prefer_auto', 'require_auto'] as $autoMode) {
            $res = $validator->validate(['collection_mode' => $autoMode] + $baseNoConsent, 45000);
            self::assertFalse($res->valid(), "Expected {$autoMode} without consent text to fail.");
            self::assertTrue($res->hasError('consent_text_required'));
        }

        $manual = $validator->validate(['collection_mode' => 'manual_only'] + $baseNoConsent, 45000);
        self::assertTrue($manual->valid(), implode(', ', $manual->errorCodes()));
    }

    public function testRequiredBuyerTextAndLocaleKeysAreValidatedAndResolvedWithFallback(): void
    {
        $validator = new PlanConfigValidator();

        $missingDefault = $this->validEnabledConfig();
        $missingDefault['texts'] = [
            'default_locale' => 'en_US',
            'label' => ['pl_PL' => 'Zaliczka', 'bad locale!' => 'Oops'],
            'checkout_disclosure' => [],
            'consent_text' => [],
        ];

        $result = $validator->validate($missingDefault, 45000);
        self::assertFalse($result->valid());
        self::assertTrue($result->hasError('required_text_missing'));
        self::assertTrue($result->hasError('invalid_text_locale'));

        $resolver = new MerchantTextResolver();
        $config = PlanConfig::fromArray($this->validEnabledConfig());

        $exact = $resolver->resolve($config, 'label', 'pl_PL');
        self::assertSame('pl_PL', $exact->sourceLocale());
        self::assertFalse($exact->usedFallback());
        self::assertSame('Zaliczka i reszta', $exact->text());

        $fallback = $resolver->resolve($config, 'checkout_disclosure', 'pl_PL');
        self::assertSame('pl_PL', $fallback->requestedLocale());
        self::assertSame('en_US', $fallback->sourceLocale());
        self::assertTrue($fallback->usedFallback());
        self::assertSame('Pay the deposit today and the balance on the due date.', $fallback->text());

        $scalarConfig = PlanConfig::fromArray([
            'label' => 'Early bird deposit',
            'checkout_disclosure' => 'Pay today, settle later.',
            'consent_text' => 'I accept the scheduled balance.',
        ]);
        self::assertSame('Early bird deposit', $scalarConfig->textVariants('label')['en_US']);
        self::assertSame('Pay today, settle later.', $scalarConfig->textVariants('checkout_disclosure')['en_US']);
        self::assertSame('I accept the scheduled balance.', $scalarConfig->textVariants('consent_text')['en_US']);
    }

    public function testDisabledPlanSkipsDueDateAndAmountGuardsWhileValidatingTimezone(): void
    {
        $validator = new PlanConfigValidator();

        $disabled = $validator->validate([
            'enabled' => false,
            'due_rule_type' => 'fixed_date',
            'due_date' => '',
            'deposit_type' => 'fixed',
            'deposit_amount' => 0,
            'timezone' => 'UTC+2',
        ]);
        self::assertTrue($disabled->valid(), implode(', ', $disabled->errorCodes()));

        foreach (['site', '+02:00', '-05:00', 'UTC+2', 'UTC-5', 'UTC+5.5', 'Europe/Warsaw'] as $tz) {
            $res = $validator->validate($this->validEnabledConfig(['timezone' => $tz]), 45000);
            self::assertTrue($res->valid(), sprintf('Expected timezone %s to be valid: %s', $tz, implode(', ', $res->errorCodes())));
        }

        $badTz = $validator->validate($this->validEnabledConfig(['timezone' => 'Mars/Phobos']), 45000);
        self::assertFalse($badTz->valid());
        self::assertTrue($badTz->hasError('invalid_timezone'));
    }
}
