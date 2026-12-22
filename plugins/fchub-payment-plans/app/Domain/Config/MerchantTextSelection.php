<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

final readonly class MerchantTextSelection
{
    public function __construct(
        private string $field,
        private string $requestedLocale,
        private string $sourceLocale,
        private string $text,
    ) {
    }

    public function field(): string
    {
        return $this->field;
    }

    public function requestedLocale(): string
    {
        return $this->requestedLocale;
    }

    public function sourceLocale(): string
    {
        return $this->sourceLocale;
    }

    public function text(): string
    {
        return $this->text;
    }

    public function usedFallback(): bool
    {
        return $this->requestedLocale !== $this->sourceLocale;
    }
}
