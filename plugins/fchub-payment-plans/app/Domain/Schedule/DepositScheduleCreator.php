<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;

final readonly class DepositScheduleCreator
{
    public function __construct(private BalanceOrderSchedulePolicy $balancePolicy = new BalanceOrderSchedulePolicy())
    {
    }

    /**
     * @param array<string, mixed>|PaymentPlanCheckoutSnapshot $checkoutSnapshot
     */
    public function create(
        PaidDepositOrder $order,
        array|PaymentPlanCheckoutSnapshot $checkoutSnapshot,
    ): ScheduleCreationPayload {
        $snapshot = is_array($checkoutSnapshot)
            ? PaymentPlanCheckoutSnapshot::fromArray($checkoutSnapshot)
            : $checkoutSnapshot;

        $this->assertCreatable($snapshot);

        $createdAtGmt = $this->createdAtGmt($order, $snapshot);
        $dueFields = $this->resolvedDueFields($snapshot, $createdAtGmt);
        $resolvedBalanceOrder = $this->balancePolicy->resolveFromCheckoutSnapshot(
            $snapshot->raw(),
            $createdAtGmt,
            $dueFields['due_at_gmt'],
        );
        $idempotencyKey = $this->idempotencyKey($order, $snapshot, $dueFields['due_at_gmt']);
        $uuid = $this->stableUuid($idempotencyKey);
        $status = $this->balancePolicy->initialStatusForSchedule([
            'collection_engine' => $snapshot->collectionEngine(),
            'created_at_gmt' => $createdAtGmt,
            'due_at_gmt' => $dueFields['due_at_gmt'],
        ], $snapshot->raw());

        return new ScheduleCreationPayload([
            'uuid' => $uuid,
            'status' => $status->value,
            'customer_id' => $order->customerId(),
            'user_id' => $order->userId(),
            'deposit_order_id' => $order->orderId(),
            'balance_order_id' => null,
            'fluentcart_subscription_id' => $order->fluentCartSubscriptionId(),
            'native_renewal_order_id' => null,
            'product_id' => $snapshot->productId(),
            'variation_id' => $snapshot->variationId(),
            'plan_kind' => $snapshot->planKind(),
            'event_start_at_gmt' => $snapshot->eventStartAtGmt(),
            'event_end_at_gmt' => $snapshot->eventEndAtGmt(),
            'event_timezone' => $snapshot->eventTimezone(),
            'due_rule_type' => $snapshot->dueRuleType(),
            'due_rule_value' => $snapshot->dueRuleValue(),
            'late_purchase_policy' => $snapshot->latePurchasePolicy(),
            'capacity_policy' => $snapshot->capacityPolicy(),
            'currency' => $snapshot->currency(),
            'product_total' => $snapshot->productTotal(),
            'deposit_amount' => $snapshot->depositAmount(),
            'balance_amount' => $snapshot->balanceAmount(),
            'tax_amount' => $snapshot->taxAmount(),
            'shipping_amount' => $snapshot->shippingAmount(),
            'fee_amount' => $snapshot->feeAmount(),
            'due_at_gmt' => $dueFields['due_at_gmt'],
            'due_at_local' => $dueFields['due_at_local'],
            'due_timezone' => $dueFields['due_timezone'],
            'payment_method' => $snapshot->paymentMethod(),
            'collection_mode' => $snapshot->collectionMode(),
            'collection_engine' => $snapshot->collectionEngine(),
            'native_subscription_uuid' => $order->nativeSubscriptionUuid(),
            'native_subscription_status' => $order->nativeSubscriptionStatus(),
            'deposit_transaction_id' => $order->transactionId(),
            'balance_transaction_id' => null,
            'attempt_count' => 0,
            'next_retry_at_gmt' => null,
            'locked_at_gmt' => null,
            'lock_token' => null,
            'paid_at_gmt' => null,
            'canceled_at_gmt' => null,
            'expires_at_gmt' => $resolvedBalanceOrder['expires_at_gmt'],
            'config' => $this->configSnapshot(
                $order,
                $snapshot,
                $status,
                $uuid,
                $idempotencyKey,
                $createdAtGmt,
                $dueFields,
                $resolvedBalanceOrder,
            ),
            'created_at_gmt' => $createdAtGmt,
            'updated_at_gmt' => $createdAtGmt,
        ]);
    }

    private function assertCreatable(PaymentPlanCheckoutSnapshot $snapshot): void
    {
        if ($snapshot->productId() <= 0) {
            throw new \InvalidArgumentException('A payment-plan schedule requires a positive product ID.');
        }

        if ($snapshot->variationId() <= 0) {
            throw new \InvalidArgumentException('A payment-plan schedule requires a positive variation ID.');
        }

        if ($snapshot->productTotal() <= 0) {
            throw new \InvalidArgumentException('A payment-plan schedule requires a positive product total.');
        }

        if ($snapshot->depositAmount() <= 0) {
            throw new \InvalidArgumentException('A payment-plan schedule requires a positive deposit amount.');
        }

        if ($snapshot->balanceAmount() < 0) {
            throw new \InvalidArgumentException('A payment-plan schedule cannot have a negative balance amount.');
        }

        if ($snapshot->dueAtGmt() === '') {
            throw new \InvalidArgumentException('A payment-plan schedule requires a GMT due date.');
        }
    }

    private function createdAtGmt(PaidDepositOrder $order, PaymentPlanCheckoutSnapshot $snapshot): string
    {
        if ($order->paidAtGmt() !== '') {
            return $order->paidAtGmt();
        }

        if ($snapshot->capturedAtGmt() !== '') {
            return $snapshot->capturedAtGmt();
        }

        return $snapshot->dueAtGmt();
    }

    private function idempotencyKey(PaidDepositOrder $order, PaymentPlanCheckoutSnapshot $snapshot, string $dueAtGmt): string
    {
        return hash('sha256', $this->encodeStable([
            'scope' => 'fchub_payment_plan_schedule',
            'deposit_order_id' => $order->orderId(),
            'fingerprint' => $snapshot->fingerprint(),
            'product_id' => $snapshot->productId(),
            'variation_id' => $snapshot->variationId(),
            'balance_amount' => $snapshot->balanceAmount(),
            'currency' => $snapshot->currency(),
            'due_at_gmt' => $dueAtGmt,
        ]));
    }

    private function stableUuid(string $idempotencyKey): string
    {
        return hash('sha256', 'fchub_payment_plan_schedule|' . $idempotencyKey);
    }

    /**
     * @param array{due_at_gmt: string, due_at_local: string, due_timezone: string} $dueFields
     * @param array<string, mixed> $resolvedBalanceOrder
     * @return array<string, mixed>
     */
    private function configSnapshot(
        PaidDepositOrder $order,
        PaymentPlanCheckoutSnapshot $snapshot,
        ScheduleStatus $status,
        string $uuid,
        string $idempotencyKey,
        string $createdAtGmt,
        array $dueFields,
        array $resolvedBalanceOrder,
    ): array {
        $config = [
            'version' => 1,
            'schedule_uuid' => $uuid,
            'checkout_snapshot_version' => $snapshot->version(),
            'initial_status' => $status->value,
            'order' => [
                'role' => PaymentPlanOrderRole::Deposit->value,
                'deposit_order_id' => $order->orderId(),
                'customer_id' => $order->customerId(),
                'user_id' => $order->userId(),
                'deposit_transaction_id' => $order->transactionId(),
                'paid_at_gmt' => $createdAtGmt,
            ],
            'product' => [
                'product_id' => $snapshot->productId(),
                'variation_id' => $snapshot->variationId(),
                'original_quantity' => $snapshot->originalQuantity(),
                'plan_kind' => $snapshot->planKind(),
            ],
            'due_rule' => [
                'type' => $snapshot->dueRuleType(),
                'value' => $snapshot->dueRuleValue(),
            ],
            'event' => $snapshot->eventSnapshot(),
            'resolved_due_date' => [
                'due_at_gmt' => $dueFields['due_at_gmt'],
                'due_at_local' => $dueFields['due_at_local'],
                'timezone' => $dueFields['due_timezone'],
            ],
            'amounts' => [
                'currency' => $snapshot->currency(),
                'product_total' => $snapshot->productTotal(),
                'deposit_amount' => $snapshot->depositAmount(),
                'balance_amount' => $snapshot->balanceAmount(),
                'tax_amount' => $snapshot->taxAmount(),
                'shipping_amount' => $snapshot->shippingAmount(),
                'fee_amount' => $snapshot->feeAmount(),
            ],
            'collection' => [
                'mode' => $snapshot->collectionMode(),
                'projection_mode' => $snapshot->projectionMode(),
                'engine' => $snapshot->collectionEngine(),
                'payment_method' => $snapshot->paymentMethod(),
                'gateway_supports_subscriptions' => $snapshot->gatewaySupportsSubscriptions(),
                'trial_days' => $snapshot->trialDays(),
            ],
            'disclosure' => $snapshot->disclosureSnapshot(),
            'consent' => $snapshot->consentSnapshot(),
            'late_purchase' => $snapshot->latePurchaseSnapshot(),
            'fingerprint' => $snapshot->fingerprint(),
            'checkout_snapshot' => $snapshot->raw(),
            'idempotency' => [
                'key' => $idempotencyKey,
                'fields' => [
                    'deposit_order_id',
                    'fingerprint',
                    'product_id',
                    'variation_id',
                    'balance_amount',
                    'currency',
                    'due_at_gmt',
                ],
            ],
        ];

        return $this->balancePolicy->withPersistedBalanceOrderConfig($config, $resolvedBalanceOrder);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodeStable(array $data): string
    {
        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * @return array{due_at_gmt: string, due_at_local: string, due_timezone: string}
     */
    private function resolvedDueFields(PaymentPlanCheckoutSnapshot $snapshot, string $createdAtGmt): array
    {
        $fallback = [
            'due_at_gmt' => $snapshot->dueAtGmt(),
            'due_at_local' => $snapshot->dueAtLocal(),
            'due_timezone' => $snapshot->dueTimezone(),
        ];

        $ruleType = $snapshot->dueRuleType();

        if ($ruleType === 'days_after_purchase') {
            return $this->resolvedRelativeDueFields($snapshot, $createdAtGmt, $fallback);
        }

        if ($ruleType !== 'fixed_date') {
            return $fallback;
        }

        $date = $this->fixedDueDate($snapshot);
        if ($date === '' || $createdAtGmt === '') {
            return $fallback;
        }

        try {
            $timezone = new DateTimeZone($fallback['due_timezone'] !== '' ? $fallback['due_timezone'] : 'UTC');
            $paidAtGmt = new DateTimeImmutable($createdAtGmt, new DateTimeZone('UTC'));
            $paidAtLocal = $paidAtGmt->setTimezone($timezone);
            $dueAtLocal = DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i:s',
                $date . ' ' . $paidAtLocal->format('H:i:s'),
                $timezone,
            );
        } catch (\Throwable) {
            return $fallback;
        }

        if (! $dueAtLocal instanceof DateTimeImmutable || $dueAtLocal->format('Y-m-d') !== $date) {
            return $fallback;
        }

        return [
            'due_at_gmt' => $dueAtLocal->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'due_at_local' => $dueAtLocal->format('Y-m-d H:i:s'),
            'due_timezone' => $timezone->getName(),
        ];
    }

    /**
     * When an offline deposit order is marked paid hours or days after checkout capture,
     * shift a days_after_purchase schedule so the customer keeps their full balance window.
     *
     * @param array{due_at_gmt: string, due_at_local: string, due_timezone: string} $fallback
     * @return array{due_at_gmt: string, due_at_local: string, due_timezone: string}
     */
    private function resolvedRelativeDueFields(
        PaymentPlanCheckoutSnapshot $snapshot,
        string $createdAtGmt,
        array $fallback,
    ): array {
        $relativeDays = (int) ($snapshot->dueRuleValue() ?? 0);
        $capturedAtGmt = $snapshot->capturedAtGmt();

        if ($relativeDays <= 0 || $createdAtGmt === '' || $capturedAtGmt === '') {
            return $fallback;
        }

        try {
            $utc = new DateTimeZone('UTC');
            $paidAt = new DateTimeImmutable($createdAtGmt, $utc);
            $capturedAt = new DateTimeImmutable($capturedAtGmt, $utc);

            if ($paidAt->getTimestamp() - $capturedAt->getTimestamp() < 3600) {
                return $fallback;
            }

            $timezone = new DateTimeZone($fallback['due_timezone'] !== '' ? $fallback['due_timezone'] : 'UTC');
            $dueAtGmt = $paidAt->modify('+' . $relativeDays . ' days');
            $dueAtLocal = $dueAtGmt->setTimezone($timezone);
        } catch (\Throwable) {
            return $fallback;
        }

        return [
            'due_at_gmt' => $dueAtGmt->format('Y-m-d H:i:s'),
            'due_at_local' => $dueAtLocal->format('Y-m-d H:i:s'),
            'due_timezone' => $timezone->getName(),
        ];
    }

    private function fixedDueDate(PaymentPlanCheckoutSnapshot $snapshot): string
    {
        foreach ([$snapshot->dueRuleValue() ?? '', $snapshot->dueAtLocal()] as $value) {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $matches) === 1) {
                return $matches[1];
            }
        }

        return '';
    }
}
