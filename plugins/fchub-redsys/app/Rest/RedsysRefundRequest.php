<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

use FChubRedsys\Redirect\RedsysCurrencyMap;
use FChubRedsys\Redirect\RedsysOrderReference;

final class RedsysRefundRequest
{
    private readonly string $orderReference;
    private readonly int $amount;
    private readonly string $currency;
    private readonly ?string $authorisationCode;

    public function __construct(
        string $orderReference,
        int $amount,
        string $currency,
        ?string $authorisationCode = null,
        ?string $operationDate = null
    ) {
        $orderReference = trim($orderReference);
        RedsysOrderReference::assertValid($orderReference);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('Redsys refund amount must be greater than zero.');
        }

        if (strlen((string) $amount) > 12) {
            throw new \InvalidArgumentException('Redsys refund amount cannot exceed 12 digits.');
        }

        $this->orderReference = $orderReference;
        $this->amount = $amount;
        $this->currency = $this->normalizeCurrency($currency);
        $this->assertOperationDateContract($operationDate);
        $this->authorisationCode = $this->normalizeAuthorisationCode($authorisationCode);
    }

    public function orderReference(): string
    {
        return $this->orderReference;
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    public function authorisationCode(): ?string
    {
        return $this->authorisationCode;
    }

    public function formattedAmount(): string
    {
        return (string) $this->amount;
    }

    private function normalizeCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if ($currency === '') {
            throw new \InvalidArgumentException('Redsys refund currency is required.');
        }

        if (preg_match('/^\d{3,4}$/', $currency) === 1) {
            $normalized = ltrim($currency, '0');
            if ($normalized === '' || strlen($normalized) > 3) {
                throw new \InvalidArgumentException('Redsys refund currency must be a valid ISO-4217 numeric code.');
            }

            return str_pad($normalized, 3, '0', STR_PAD_LEFT);
        }

        return RedsysCurrencyMap::toNumericIso($currency);
    }

    private function normalizeAuthorisationCode(?string $authorisationCode): ?string
    {
        return RedsysRefundAuthorisationCode::normalizeOptional($authorisationCode);
    }

    private function assertOperationDateContract(?string $operationDate): void
    {
        if ($operationDate === null || trim($operationDate) === '') {
            return;
        }

        throw new \InvalidArgumentException(
            'Redsys refund operation-date matching is not implemented yet; refusing an ambiguous refund request.'
        );
    }
}
