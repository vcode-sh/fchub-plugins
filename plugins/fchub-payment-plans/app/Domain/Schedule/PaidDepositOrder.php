<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Schedule;

use FChubPaymentPlans\Domain\OrderModel\PaymentPlanOrderRole;

final readonly class PaidDepositOrder
{
    public function __construct(
        private int $orderId,
        private int $customerId,
        private ?int $userId = null,
        private ?int $transactionId = null,
        private ?int $fluentCartSubscriptionId = null,
        private ?string $nativeSubscriptionUuid = null,
        private ?string $nativeSubscriptionStatus = null,
        private string $paidAtGmt = '',
    ) {
        if ($this->orderId <= 0) {
            throw new \InvalidArgumentException('A paid deposit order requires a positive order ID.');
        }

        if ($this->customerId <= 0) {
            throw new \InvalidArgumentException('A paid deposit order requires a positive customer ID.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            self::intValue($data['order_id'] ?? $data['deposit_order_id'] ?? $data['id'] ?? 0),
            self::intValue($data['customer_id'] ?? 0),
            self::nullableInt($data['user_id'] ?? null),
            self::nullableInt($data['transaction_id'] ?? $data['deposit_transaction_id'] ?? null),
            self::nullableInt($data['fluentcart_subscription_id'] ?? $data['subscription_id'] ?? null),
            self::nullableString($data['native_subscription_uuid'] ?? $data['subscription_uuid'] ?? null),
            self::nullableString($data['native_subscription_status'] ?? $data['subscription_status'] ?? null),
            self::stringValue($data['paid_at_gmt'] ?? $data['paid_at'] ?? $data['created_at_gmt'] ?? ''),
        );
    }

    public function orderId(): int
    {
        return $this->orderId;
    }

    public function customerId(): int
    {
        return $this->customerId;
    }

    public function userId(): ?int
    {
        return $this->userId;
    }

    public function transactionId(): ?int
    {
        return $this->transactionId;
    }

    public function fluentCartSubscriptionId(): ?int
    {
        return $this->fluentCartSubscriptionId;
    }

    public function nativeSubscriptionUuid(): ?string
    {
        return $this->nativeSubscriptionUuid;
    }

    public function nativeSubscriptionStatus(): ?string
    {
        return $this->nativeSubscriptionStatus;
    }

    public function paidAtGmt(): string
    {
        return $this->paidAtGmt;
    }

    public function role(): PaymentPlanOrderRole
    {
        return PaymentPlanOrderRole::Deposit;
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || ! is_numeric($value)) {
            return null;
        }

        $integer = (int) $value;

        return $integer > 0 ? $integer : null;
    }

    private static function nullableString(mixed $value): ?string
    {
        $string = self::stringValue($value);

        return $string === '' ? null : $string;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
