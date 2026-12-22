<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Checkout;

use FChubPaymentPlans\Domain\Config\MerchantTextSelection;

final readonly class CheckoutTextSnapshot
{
    public function __construct(
        private string $field,
        private string $text,
        private string $requestedLocale,
        private string $sourceLocale,
        private bool $usedFallback,
    ) {
    }

    public static function fromSelection(MerchantTextSelection $selection): self
    {
        return new self(
            $selection->field(),
            $selection->text(),
            $selection->requestedLocale(),
            $selection->sourceLocale(),
            $selection->usedFallback(),
        );
    }

    public function text(): string
    {
        return $this->text;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'text' => $this->text,
            'requested_locale' => $this->requestedLocale,
            'source_locale' => $this->sourceLocale,
            'used_fallback' => $this->usedFallback,
        ];
    }
}
