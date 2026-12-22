<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Balance;

use FluentCart\App\Models\Order;

final readonly class NativeBalanceOrderResult
{
    public function __construct(
        private int $scheduleId,
        private Order $order,
        private string $url,
        private bool $createdNewOrder,
    ) {
    }

    public function scheduleId(): int
    {
        return $this->scheduleId;
    }

    public function order(): Order
    {
        return $this->order;
    }

    public function orderId(): int
    {
        return (int) $this->order->id;
    }

    public function url(): string
    {
        return $this->url;
    }

    public function paymentLink(): string
    {
        return $this->url;
    }

    public function createdNewOrder(): bool
    {
        return $this->createdNewOrder;
    }
}
