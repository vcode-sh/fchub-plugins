<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

final readonly class NativeBalancePaymentLinkGuardResult
{
    public function __construct(
        private int $scheduleId,
        private int $orderId,
        private int $amount,
        private string $currency,
    ) {
    }

    public function scheduleId(): int
    {
        return $this->scheduleId;
    }

    public function orderId(): int
    {
        return $this->orderId;
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    /**
     * @return array<string, mixed>
     */
    public function cartFlags(): array
    {
        return [
            'is_locked' => 'yes',
            'disable_coupons' => 'yes',
            'fchub_payment_plan_balance' => [
                'schedule_id' => $this->scheduleId,
                'balance_order_id' => $this->orderId,
                'amount' => $this->amount,
                'currency' => $this->currency,
            ],
        ];
    }
}
