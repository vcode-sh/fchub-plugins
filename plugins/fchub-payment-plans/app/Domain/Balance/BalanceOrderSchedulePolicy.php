<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FChubPaymentPlans\Domain\Checkout\CheckoutProjectionMode;
use FChubPaymentPlans\Domain\Schedule\PaymentPlanCheckoutSnapshot;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatus;
use FChubPaymentPlans\Support\Constants;

final class BalanceOrderSchedulePolicy
{
    /**
     * @param array<string, mixed> $checkoutSnapshot
     * @return array{
     *     allow_early_payment: bool,
     *     send_balance_link_immediately: bool,
     *     payment_link_ttl_days: int,
     *     late_purchase_immediate: bool,
     *     payable_from_gmt: string,
     *     expires_at_gmt: string
     * }
     */
    public function resolveFromCheckoutSnapshot(array $checkoutSnapshot, string $createdAtGmt, string $dueAtGmt): array
    {
        $snapshot = PaymentPlanCheckoutSnapshot::fromArray($checkoutSnapshot);
        $allowEarlyPayment = $this->boolValue(
            $this->firstValue($checkoutSnapshot, [
                ['allow_early_payment'],
                ['product_profile', 'allow_early_payment'],
                ['config_snapshot', 'allow_early_payment'],
                ['config', 'allow_early_payment'],
            ]),
            true,
        );
        $sendBalanceLinkImmediately = $this->boolValue(
            $this->firstValue($checkoutSnapshot, [
                ['send_balance_link_immediately'],
                ['product_profile', 'send_balance_link_immediately'],
                ['config_snapshot', 'send_balance_link_immediately'],
                ['config', 'send_balance_link_immediately'],
            ]),
            false,
        );
        $ttlDays = max(1, $this->intValue(
            $this->firstValue($checkoutSnapshot, [
                ['payment_link_ttl_days'],
                ['product_profile', 'payment_link_ttl_days'],
                ['config_snapshot', 'payment_link_ttl_days'],
                ['config', 'payment_link_ttl_days'],
            ]),
            30,
        ));

        $latePurchase = is_array($checkoutSnapshot['late_purchase'] ?? null) ? $checkoutSnapshot['late_purchase'] : [];
        $latePurchasePolicy = $snapshot->latePurchasePolicy();
        $latePurchaseImmediate = $this->boolValue($latePurchase['late'] ?? false)
            && (
                $latePurchasePolicy === 'deposit_with_immediate_balance_link'
                || $this->stringValue($latePurchase['action'] ?? '') === 'create_immediate_balance_link'
            );

        $payableFromGmt = ($allowEarlyPayment || $latePurchaseImmediate) ? $createdAtGmt : $dueAtGmt;
        $expiresAnchor = $latePurchaseImmediate ? $createdAtGmt : $dueAtGmt;

        return [
            'allow_early_payment' => $allowEarlyPayment,
            'send_balance_link_immediately' => $sendBalanceLinkImmediately,
            'payment_link_ttl_days' => $ttlDays,
            'late_purchase_immediate' => $latePurchaseImmediate,
            'payable_from_gmt' => $payableFromGmt,
            'expires_at_gmt' => $this->addDays($expiresAnchor, $ttlDays),
        ];
    }

    /**
     * @param array<string, mixed> $schedule
     * @return array{
     *     allow_early_payment: bool,
     *     send_balance_link_immediately: bool,
     *     payment_link_ttl_days: int,
     *     late_purchase_immediate: bool,
     *     payable_from_gmt: string,
     *     expires_at_gmt: string,
     *     config: array<string, mixed>,
     *     balance_order: array<string, mixed>
     * }
     */
    public function resolveForSchedule(array $schedule): array
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $checkoutSnapshot = is_array($config['checkout_snapshot'] ?? null) ? $config['checkout_snapshot'] : [];
        $createdAtGmt = $this->stringValue($schedule['created_at_gmt'] ?? ($checkoutSnapshot['captured_at_gmt'] ?? $schedule['due_at_gmt'] ?? ''));
        $dueAtGmt = $this->stringValue($schedule['due_at_gmt'] ?? ($checkoutSnapshot['due_at_gmt'] ?? ''));
        $derived = $this->resolveFromCheckoutSnapshot($checkoutSnapshot, $createdAtGmt, $dueAtGmt);
        $persisted = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];

        return [
            'allow_early_payment' => $derived['allow_early_payment'],
            'send_balance_link_immediately' => $this->boolValue(
                $config['send_balance_link_immediately'] ?? null,
                $derived['send_balance_link_immediately'],
            ),
            'payment_link_ttl_days' => $derived['payment_link_ttl_days'],
            'late_purchase_immediate' => $derived['late_purchase_immediate'],
            'payable_from_gmt' => $this->stringValue($persisted['payable_from_gmt'] ?? '') ?: $derived['payable_from_gmt'],
            'expires_at_gmt' => $this->stringValue($persisted['expires_at_gmt'] ?? ($schedule['expires_at_gmt'] ?? '')) ?: $derived['expires_at_gmt'],
            'config' => $config,
            'balance_order' => $persisted,
        ];
    }

    /**
     * Recalculate payable_from_gmt and expires_at_gmt from a newly rescheduled due date,
     * ignoring stale persisted values in config.balance_order.
     *
     * @param array<string, mixed> $schedule
     * @return array{
     *     allow_early_payment: bool,
     *     send_balance_link_immediately: bool,
     *     payment_link_ttl_days: int,
     *     late_purchase_immediate: bool,
     *     payable_from_gmt: string,
     *     expires_at_gmt: string,
     *     config: array<string, mixed>,
     *     balance_order: array<string, mixed>
     * }
     */
    public function resolveForRescheduled(array $schedule, string $newDueAtGmt): array
    {
        $config = is_array($schedule['config'] ?? null) ? $schedule['config'] : [];
        $checkoutSnapshot = is_array($config['checkout_snapshot'] ?? null) ? $config['checkout_snapshot'] : [];
        $createdAtGmt = $this->stringValue($schedule['created_at_gmt'] ?? ($checkoutSnapshot['captured_at_gmt'] ?? $newDueAtGmt));
        $derived = $this->resolveFromCheckoutSnapshot($checkoutSnapshot, $createdAtGmt, $newDueAtGmt);
        $persisted = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];

        $payableFromGmt = $derived['allow_early_payment'] ? $createdAtGmt : $newDueAtGmt;
        $expiresAtGmt = $this->addDays($newDueAtGmt, $derived['payment_link_ttl_days']);

        return [
            'allow_early_payment' => $derived['allow_early_payment'],
            'send_balance_link_immediately' => $this->boolValue(
                $config['send_balance_link_immediately'] ?? null,
                $derived['send_balance_link_immediately'],
            ),
            'payment_link_ttl_days' => $derived['payment_link_ttl_days'],
            'late_purchase_immediate' => false,
            'payable_from_gmt' => $payableFromGmt,
            'expires_at_gmt' => $expiresAtGmt,
            'config' => $config,
            'balance_order' => $persisted,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $resolved
     * @return array<string, mixed>
     */
    public function withPersistedBalanceOrderConfig(
        array $config,
        array $resolved,
        ?string $precreatedAtGmt = null,
        ?string $guestTokenHash = null,
    ): array {
        $balanceOrder = is_array($config[Constants::BALANCE_ORDER_CONFIG_KEY] ?? null)
            ? $config[Constants::BALANCE_ORDER_CONFIG_KEY]
            : [];

        $balanceOrder['payable_from_gmt'] = $this->stringValue($resolved['payable_from_gmt'] ?? '');
        $balanceOrder['expires_at_gmt'] = $this->stringValue($resolved['expires_at_gmt'] ?? '');

        if ($precreatedAtGmt !== null && $precreatedAtGmt !== '') {
            $balanceOrder['precreated_at_gmt'] = $precreatedAtGmt;
        }

        if ($guestTokenHash !== null && $guestTokenHash !== '') {
            $balanceOrder['guest_token_hash'] = $guestTokenHash;
            // Backwards-compatible fallback for older tests/runtime reads.
            $config['guest_token_hash'] = $guestTokenHash;
        }

        $config[Constants::BALANCE_ORDER_CONFIG_KEY] = $balanceOrder;

        return $config;
    }

    /**
     * @param array<string, mixed> $schedule
     * @param array<string, mixed> $checkoutSnapshot
     */
    public function initialStatusForSchedule(array $schedule, array $checkoutSnapshot): ScheduleStatus
    {
        if ((string) ($schedule['collection_engine'] ?? '') === 'fluentcart_subscription') {
            return ScheduleStatus::AutoScheduled;
        }

        $createdAtGmt = $this->stringValue($schedule['created_at_gmt'] ?? '');
        $dueAtGmt = $this->stringValue($schedule['due_at_gmt'] ?? '');
        $resolved = $this->resolveFromCheckoutSnapshot(
            $checkoutSnapshot,
            $createdAtGmt,
            $dueAtGmt,
        );

        $isImmediateOrPastDue = $resolved['late_purchase_immediate']
            || ($dueAtGmt !== '' && $createdAtGmt !== '' && $dueAtGmt <= $createdAtGmt);

        return $isImmediateOrPastDue
            ? ScheduleStatus::ManualRequired
            : ScheduleStatus::Pending;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function isPayable(array $schedule, ?string $nowGmt = null): bool
    {
        $payableFrom = $this->resolveForSchedule($schedule)['payable_from_gmt'];
        $now = $nowGmt !== null && $nowGmt !== '' ? $nowGmt : gmdate('Y-m-d H:i:s');

        return $payableFrom !== '' && $payableFrom <= $now;
    }

    /**
     * @param array<string, mixed> $schedule
     */
    public function isExpired(array $schedule, ?string $nowGmt = null): bool
    {
        $expiresAt = $this->resolveForSchedule($schedule)['expires_at_gmt'];
        if ($expiresAt === '') {
            return false;
        }

        $now = $nowGmt !== null && $nowGmt !== '' ? $nowGmt : gmdate('Y-m-d H:i:s');

        return $expiresAt <= $now;
    }

    public function formatForTimezone(string $gmtDate, string $timezone): string
    {
        if ($gmtDate === '') {
            return '';
        }

        try {
            $date = new \DateTimeImmutable($gmtDate, new \DateTimeZone('UTC'));
            $zone = new \DateTimeZone($timezone !== '' ? $timezone : 'UTC');

            return $date->setTimezone($zone)->format('M j, Y g:i A');
        } catch (\Throwable) {
            return $gmtDate;
        }
    }

    private function addDays(string $gmtDate, int $days): string
    {
        try {
            return (new \DateTimeImmutable($gmtDate, new \DateTimeZone('UTC')))
                ->modify('+' . max(1, $days) . ' days')
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return $gmtDate;
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param list<list<string>> $paths
     */
    private function firstValue(array $data, array $paths): mixed
    {
        foreach ($paths as $path) {
            $value = $data;
            $resolved = true;

            foreach ($path as $segment) {
                if (! is_array($value) || ! array_key_exists($segment, $value)) {
                    $resolved = false;
                    break;
                }

                $value = $value[$segment];
            }

            if ($resolved) {
                return $value;
            }
        }

        return null;
    }

    private function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function intValue(mixed $value, int $fallback): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : $fallback;
    }

    private function boolValue(mixed $value, bool $fallback = false): bool
    {
        if ($value === null || $value === '') {
            return $fallback;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
