<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Domain;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\DueDate\LatePurchaseAction;
use InvalidArgumentException;

final class DueDateResolverTest extends DomainTestCase
{
    public function testFixedDateResolutionUsesPurchaseClockTimeInConfiguredTimezone(): void
    {
        $config = PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-09-15',
            'due_time' => '',
            'timezone' => 'Europe/Warsaw',
        ]));

        $resolved = (new DueDateResolver())->resolve(
            $config,
            new DateTimeImmutable('2026-08-01 10:00:00', new DateTimeZone('UTC')),
        );

        self::assertSame('2026-09-15 12:00:00', $resolved->dueAtLocal());
        self::assertSame('Europe/Warsaw', $resolved->timezone());
        self::assertSame('2026-09-15 10:00:00', $resolved->dueAtGmt()->format('Y-m-d H:i:s'));
        self::assertFalse($resolved->latePurchaseDecision()->late());
        self::assertSame(LatePurchaseAction::ContinuePlan, $resolved->latePurchaseDecision()->action());
    }

    public function testSiteTimezonePlaceholderFallsBackToProvidedSiteTimezone(): void
    {
        $config = PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-09-15',
            'timezone' => 'site',
        ]));

        $resolved = (new DueDateResolver())->resolve(
            $config,
            new DateTimeImmutable('2026-08-01 14:00:00', new DateTimeZone('UTC')),
            'America/New_York',
        );

        self::assertSame('America/New_York', $resolved->timezone());
        self::assertSame('2026-09-15 10:00:00', $resolved->dueAtLocal());
        self::assertSame('2026-09-15 14:00:00', $resolved->dueAtGmt()->format('Y-m-d H:i:s'));
    }

    public function testDaysBeforeEventUsesEventTimezoneAndSupportsZeroDayOffset(): void
    {
        $thirtyDays = PlanConfig::fromArray($this->validEnabledConfig([
            'due_rule_type' => 'days_before_event',
            'days_before_event' => 30,
            'event' => [
                'start_date' => '2026-10-20',
                'start_time' => '15:00',
                'timezone' => 'Europe/Madrid',
            ],
        ]));
        $resolved = (new DueDateResolver())->resolve(
            $thirtyDays,
            new DateTimeImmutable('2026-08-01 10:00:00', new DateTimeZone('UTC')),
        );

        self::assertSame('2026-09-20 15:00:00', $resolved->dueAtLocal());
        self::assertSame('Europe/Madrid', $resolved->timezone());
        self::assertSame('2026-09-20 13:00:00', $resolved->dueAtGmt()->format('Y-m-d H:i:s'));

        $sameDay = PlanConfig::fromArray($this->validEnabledConfig([
            'due_rule_type' => 'days_before_event',
            'days_before_event' => 0,
            'event' => [
                'start_date' => '2026-10-20',
                'start_time' => '',
                'timezone' => 'Europe/Madrid',
            ],
        ]));
        $resolvedSameDay = (new DueDateResolver())->resolve(
            $sameDay,
            new DateTimeImmutable('2026-08-01 10:00:00', new DateTimeZone('UTC')),
        );

        self::assertSame('2026-10-20 09:00:00', $resolvedSameDay->dueAtLocal());
    }

    public function testDaysAfterPurchasePreservesLocalWallTimeAcrossDstTransition(): void
    {
        // Europe/Warsaw springs forward on 2026-03-29 (CET UTC+1 -> CEST UTC+2).
        $config = PlanConfig::fromArray($this->validEnabledConfig([
            'due_rule_type' => 'days_after_purchase',
            'relative_days' => 10,
            'timezone' => 'Europe/Warsaw',
        ]));

        // 2026-03-25 09:15:00 UTC = 10:15:00 CET; +10 calendar days in Warsaw = 2026-04-04 10:15:00 CEST (08:15:00 UTC).
        $resolved = (new DueDateResolver())->resolve(
            $config,
            new DateTimeImmutable('2026-03-25 09:15:00', new DateTimeZone('UTC')),
        );

        self::assertSame('2026-04-04 10:15:00', $resolved->dueAtLocal());
        self::assertSame('2026-04-04 08:15:00', $resolved->dueAtGmt()->format('Y-m-d H:i:s'));
    }

    public function testDaysBeforeEventIsDstSafeAcrossSpringForwardAndFallBackBoundaries(): void
    {
        $springConfig = PlanConfig::fromArray($this->validEnabledConfig([
            'due_rule_type' => 'days_before_event',
            'days_before_event' => 1,
            'event' => [
                'start_date' => '2026-03-30',
                'start_time' => '09:00',
                'timezone' => 'Europe/Warsaw',
            ],
        ]));
        $spring = (new DueDateResolver())->resolve(
            $springConfig,
            new DateTimeImmutable('2026-03-01 10:00:00', new DateTimeZone('UTC')),
        );
        self::assertSame('2026-03-29 09:00:00', $spring->dueAtLocal());
        self::assertSame('2026-03-29 07:00:00', $spring->dueAtGmt()->format('Y-m-d H:i:s'));

        // Europe/Warsaw falls back on 2026-10-25 (CEST UTC+2 -> CET UTC+1).
        $autumnConfig = PlanConfig::fromArray($this->validEnabledConfig([
            'due_rule_type' => 'days_before_event',
            'days_before_event' => 2,
            'event' => [
                'start_date' => '2026-10-26',
                'start_time' => '10:00',
                'timezone' => 'Europe/Warsaw',
            ],
        ]));
        $autumn = (new DueDateResolver())->resolve(
            $autumnConfig,
            new DateTimeImmutable('2026-10-01 10:00:00', new DateTimeZone('UTC')),
        );
        self::assertSame('2026-10-24 10:00:00', $autumn->dueAtLocal());
        self::assertSame('2026-10-24 08:00:00', $autumn->dueAtGmt()->format('Y-m-d H:i:s'));
    }

    public function testFixedDateResolutionHandlesDstSpringForwardGapGracefully(): void
    {
        $config = PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-03-29',
            'due_time' => '',
            'timezone' => 'Europe/Warsaw',
        ]));

        // 2026-03-01 01:30:00 UTC is 02:30:00 in Europe/Warsaw (CET), which falls in the
        // non-existent 02:00-03:00 spring-forward gap on 2026-03-29.
        $resolved = (new DueDateResolver())->resolve(
            $config,
            new DateTimeImmutable('2026-03-01 01:30:00', new DateTimeZone('UTC')),
        );

        self::assertSame('2026-03-29 03:30:00', $resolved->dueAtLocal());
        self::assertSame('2026-03-29 01:30:00', $resolved->dueAtGmt()->format('Y-m-d H:i:s'));
    }

    public function testSupportsIntegerAndFractionalUtcOffsetTimezones(): void
    {
        $resolver = new DueDateResolver();
        $purchaseAt = new DateTimeImmutable('2026-08-01 10:00:00', new DateTimeZone('UTC'));

        $plusTwo = $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-09-15',
            'timezone' => 'UTC+2',
        ])), $purchaseAt);
        self::assertSame('2026-09-15 12:00:00', $plusTwo->dueAtLocal());
        self::assertSame('+02:00', $plusTwo->timezone());

        $indiaHalfHour = $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-09-15',
            'timezone' => 'UTC+5.5',
        ])), $purchaseAt);
        self::assertSame('2026-09-15 15:30:00', $indiaHalfHour->dueAtLocal());
        self::assertSame('+05:30', $indiaHalfHour->timezone());
        self::assertSame('2026-09-15 10:00:00', $indiaHalfHour->dueAtGmt()->format('Y-m-d H:i:s'));

        $negativeColon = $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-09-15',
            'timezone' => 'UTC-3:30',
        ])), $purchaseAt);
        self::assertSame('2026-09-15 06:30:00', $negativeColon->dueAtLocal());
        self::assertSame('-03:30', $negativeColon->timezone());
    }

    public function testExactDueTimestampBoundaryCountsAsLatePurchaseForAllPolicies(): void
    {
        $resolver = new DueDateResolver();
        $exactBoundary = new DateTimeImmutable('2026-09-15 10:00:00', new DateTimeZone('UTC'));

        $cases = [
            'pay_full_now' => LatePurchaseAction::PayFullNow,
            'block_checkout' => LatePurchaseAction::BlockCheckout,
            'deposit_with_immediate_balance_link' => LatePurchaseAction::CreateImmediateBalanceLink,
        ];

        foreach ($cases as $policy => $expectedAction) {
            $resolved = $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
                'due_date' => '2026-09-15',
                'timezone' => 'UTC',
                'late_purchase_policy' => $policy,
            ])), $exactBoundary);

            self::assertTrue($resolved->latePurchaseDecision()->late(), $policy);
            self::assertSame($expectedAction, $resolved->latePurchaseDecision()->action(), $policy);
        }
    }

    public function testLeapYearDateResolvesWhileImpossibleCalendarDatesAndInvalidTimezonesThrow(): void
    {
        $resolver = new DueDateResolver();
        $purchaseAt = new DateTimeImmutable('2028-01-15 10:00:00', new DateTimeZone('UTC'));

        $leap = $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2028-02-29',
            'timezone' => 'UTC',
        ])), $purchaseAt);
        self::assertSame('2028-02-29 10:00:00', $leap->dueAtLocal());

        foreach (['2026-02-29', '2026-04-31', '2026-13-01', 'not-a-date', ''] as $badDate) {
            try {
                $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
                    'due_date' => $badDate,
                    'timezone' => 'UTC',
                ])), $purchaseAt);
                self::fail(sprintf('Expected invalid date "%s" to throw InvalidArgumentException.', $badDate));
            } catch (InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(InvalidArgumentException::class);
        $resolver->resolve(PlanConfig::fromArray($this->validEnabledConfig([
            'due_date' => '2026-09-15',
            'timezone' => 'Mars/Olympus_Mons',
        ])), $purchaseAt);
    }
}
