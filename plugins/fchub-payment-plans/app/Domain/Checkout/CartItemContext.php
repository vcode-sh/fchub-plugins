<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

final readonly class CartItemContext
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        private int $productId,
        private int $variationId,
        private int $quantity,
        private int $unitPriceMinor,
        private int $lineTotalMinor,
        private string $paymentType,
        private array $raw,
    ) {
    }

    /**
     * @param array<string, mixed> $item
     */
    public static function fromArray(array $item): ?self
    {
        $productId = self::intValue($item['post_id'] ?? $item['product_id'] ?? 0);
        $variationId = self::intValue($item['object_id'] ?? $item['variation_id'] ?? $item['id'] ?? 0);

        if ($productId <= 0 || $variationId <= 0) {
            return null;
        }

        $quantity = max(1, self::intValue($item['quantity'] ?? 1));
        $unitPrice = self::intValue($item['unit_price'] ?? $item['item_price'] ?? 0);
        $lineTotal = self::intValue($item['line_total'] ?? $item['subtotal'] ?? ($unitPrice * $quantity));

        return new self(
            $productId,
            $variationId,
            $quantity,
            $unitPrice,
            $lineTotal > 0 ? $lineTotal : $unitPrice * $quantity,
            self::stringValue($item['payment_type'] ?? ($item['other_info']['payment_type'] ?? 'onetime')),
            $item,
        );
    }

    public function productId(): int
    {
        return $this->productId;
    }

    public function variationId(): int
    {
        return $this->variationId;
    }

    public function quantity(): int
    {
        return $this->quantity;
    }

    public function unitPriceMinor(): int
    {
        return $this->unitPriceMinor;
    }

    public function lineTotalMinor(): int
    {
        return $this->lineTotalMinor;
    }

    public function paymentType(): string
    {
        return $this->paymentType;
    }

    public function paymentPlanPurchaseMode(): string
    {
        $otherInfo = is_array($this->raw['other_info'] ?? null) ? $this->raw['other_info'] : [];

        return self::stringValue($otherInfo['fchub_payment_plan_purchase_mode'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }

    private static function intValue(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function stringValue(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
