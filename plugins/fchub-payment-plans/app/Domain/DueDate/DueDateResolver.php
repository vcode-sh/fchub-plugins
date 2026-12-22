<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\DueDate;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Config\PlanConfig;
use FChubPaymentPlans\Domain\ProductModel\DueDateRuleType;
use InvalidArgumentException;

final class DueDateResolver
{
    public function resolve(PlanConfig $config, DateTimeImmutable $purchaseAt, string $siteTimezone = 'UTC'): ResolvedDueDate
    {
        $rule = $config->dueDateRule();
        $localDueDate = match ($rule->type()) {
            DueDateRuleType::FixedDate => $this->resolveFixedDate($config, $purchaseAt, $siteTimezone),
            DueDateRuleType::DaysBeforeEvent => $this->resolveDaysBeforeEvent($config, $siteTimezone),
            DueDateRuleType::DaysAfterPurchase => $this->resolveDaysAfterPurchase($config, $purchaseAt, $siteTimezone),
        };
        $dueAtGmt = $localDueDate->setTimezone(new DateTimeZone('UTC'));
        $purchaseAtGmt = $purchaseAt->setTimezone(new DateTimeZone('UTC'));
        $lateDecision = LatePurchaseDecision::forPolicy($dueAtGmt <= $purchaseAtGmt, $config->latePurchasePolicy());

        return new ResolvedDueDate(
            $dueAtGmt,
            $localDueDate->format('Y-m-d H:i:s'),
            $localDueDate->getTimezone()->getName(),
            $rule,
            $lateDecision,
        );
    }

    private function resolveFixedDate(PlanConfig $config, DateTimeImmutable $purchaseAt, string $siteTimezone): DateTimeImmutable
    {
        $timezone = $this->resolveTimezone($config->string('timezone'), $siteTimezone);
        $purchaseLocal = $purchaseAt->setTimezone($timezone);

        return $this->localDateTime(
            $config->string('due_date'),
            $purchaseLocal->format('H:i:s'),
            $timezone,
            'fixed due date',
        );
    }

    private function resolveDaysBeforeEvent(PlanConfig $config, string $siteTimezone): DateTimeImmutable
    {
        $event = $config->eventSchedule();
        $eventStart = $this->localDateTime(
            $event->startDate(),
            $event->startTime() ?: '09:00',
            $this->resolveTimezone($event->timezone(), $siteTimezone),
            'event start date',
        );

        return $eventStart->sub(new DateInterval('P' . $config->int('days_before_event') . 'D'));
    }

    private function resolveDaysAfterPurchase(PlanConfig $config, DateTimeImmutable $purchaseAt, string $siteTimezone): DateTimeImmutable
    {
        $timezone = $this->resolveTimezone($config->string('timezone'), $siteTimezone);
        $purchaseLocal = $purchaseAt->setTimezone($timezone);

        return $purchaseLocal->add(new DateInterval('P' . $config->int('relative_days') . 'D'));
    }

    private function resolveTimezone(string $timezone, string $siteTimezone): DateTimeZone
    {
        $name = $timezone === '' || $timezone === 'site' ? $siteTimezone : $timezone;
        $normalized = $this->normalizeUtcOffset($name);

        try {
            return new DateTimeZone($normalized);
        } catch (\Throwable $throwable) {
            throw new InvalidArgumentException('Invalid timezone: ' . $name, 0, $throwable);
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

    private function localDateTime(string $date, string $time, DateTimeZone $timezone, string $label): DateTimeImmutable
    {
        $time = $this->normalizeTime($time);

        if ($date === '' || $time === null || ! $this->isValidCalendarDate($date) || ! $this->isValidClockTime($time)) {
            throw new InvalidArgumentException('Invalid ' . $label . '.');
        }

        $dateTime = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date . ' ' . $time, $timezone);
        $lastErrors = DateTimeImmutable::getLastErrors();
        $hasParseErrors = is_array($lastErrors)
            && (($lastErrors['warning_count'] ?? 0) > 0 || ($lastErrors['error_count'] ?? 0) > 0);

        // Allow PHP's DST spring-forward adjustment on valid local dates while rejecting invalid dates/times.
        if (! $dateTime instanceof DateTimeImmutable || $hasParseErrors || $dateTime->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Invalid ' . $label . '.');
        }

        return $dateTime;
    }

    private function isValidCalendarDate(string $date): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $matches) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]);
    }

    private function isValidClockTime(string $time): bool
    {
        if (preg_match('/^(\d{2}):(\d{2}):(\d{2})$/', $time, $matches) !== 1) {
            return false;
        }

        return (int) $matches[1] <= 23 && (int) $matches[2] <= 59 && (int) $matches[3] <= 59;
    }

    private function normalizeTime(string $time): ?string
    {
        if (preg_match('/^\d{2}:\d{2}$/', $time) === 1) {
            return $time . ':00';
        }

        return preg_match('/^\d{2}:\d{2}:\d{2}$/', $time) === 1 ? $time : null;
    }
}
