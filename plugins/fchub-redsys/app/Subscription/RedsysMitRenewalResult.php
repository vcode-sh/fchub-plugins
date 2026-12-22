<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Support\RedsysResponseCodes;

final class RedsysMitRenewalResult
{
    /** @var array<string, mixed> */
    private readonly array $payload;

    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly int $httpStatusCode,
        private readonly string $orderReference,
        private readonly int $amount,
        private readonly string $currency,
        private readonly string $responseCode,
        private readonly string $merchantCode,
        private readonly string $terminal,
        private readonly ?string $authorisationCode,
        private readonly RedsysStoredCredential $originalStoredCredential,
        private readonly RedsysStoredCredential $storedCredential,
        array $payload
    ) {
        $this->payload = $payload;
    }

    public function httpStatusCode(): int
    {
        return $this->httpStatusCode;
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

    public function responseCode(): string
    {
        return $this->responseCode;
    }

    public function normalisedResponseCode(): int
    {
        return RedsysResponseCodes::normalize($this->responseCode);
    }

    public function merchantCode(): string
    {
        return $this->merchantCode;
    }

    public function terminal(): string
    {
        return $this->terminal;
    }

    public function authorisationCode(): ?string
    {
        return $this->authorisationCode;
    }

    public function isSuccessful(): bool
    {
        return RedsysResponseCodes::isPaymentAuthorised($this->responseCode);
    }

    public function storedCredential(): RedsysStoredCredential
    {
        return $this->storedCredential;
    }

    public function credentialChanged(): bool
    {
        return $this->originalStoredCredential->toPlainArray() !== $this->storedCredential->toPlainArray();
    }

    public function shouldPersistStoredCredential(): bool
    {
        return $this->isSuccessful() && $this->credentialChanged();
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->payload;
    }
}
