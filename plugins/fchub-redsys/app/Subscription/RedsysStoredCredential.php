<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

final class RedsysStoredCredential
{
    private readonly string $merchantIdentifier;
    private readonly ?string $cofTransactionId;
    private readonly ?string $expiryDate;

    public function __construct(
        string $merchantIdentifier,
        ?string $cofTransactionId = null,
        ?string $expiryDate = null
    ) {
        $merchantIdentifier = trim($merchantIdentifier);
        if ($merchantIdentifier === '') {
            throw new \InvalidArgumentException('Redsys merchant identifier is required.');
        }

        $this->merchantIdentifier = $merchantIdentifier;
        $this->cofTransactionId = self::normalizeOptional($cofTransactionId);
        $this->expiryDate = self::normalizeOptional($expiryDate);
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromNotificationPayload(array $payload): self
    {
        return new self(
            trim((string) ($payload['Ds_Merchant_Identifier'] ?? $payload['DS_MERCHANT_IDENTIFIER'] ?? '')),
            self::normalizeOptional($payload['Ds_Merchant_Cof_Txnid'] ?? $payload['DS_MERCHANT_COF_TXNID'] ?? null),
            self::normalizeOptional($payload['Ds_ExpiryDate'] ?? $payload['DS_EXPIRYDATE'] ?? null)
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $protector = new RedsysStoredCredentialProtector();

        if ($protector->looksProtected($data)) {
            return $protector->open($data);
        }

        return self::fromPlainArray($data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromProtectedArray(array $data): self
    {
        $protector = new RedsysStoredCredentialProtector();

        if (!$protector->looksProtected($data)) {
            throw new \InvalidArgumentException('Redsys stored credential must use the protected payload format.');
        }

        return $protector->open($data);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $binding
     */
    public static function fromProtectedArrayForBinding(array $data, array $binding): self
    {
        $protector = new RedsysStoredCredentialProtector();

        if (!$protector->looksProtected($data)) {
            throw new \InvalidArgumentException('Redsys stored credential must use the protected payload format.');
        }

        return $protector->open($data, $binding);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromPlainArray(array $data): self
    {
        return new self(
            trim((string) ($data['redsys_merchant_identifier'] ?? $data['merchant_identifier'] ?? '')),
            self::normalizeOptional($data['redsys_cof_txnid'] ?? $data['cof_txnid'] ?? null),
            self::normalizeOptional($data['redsys_expiry_date'] ?? $data['expiry_date'] ?? null)
        );
    }

    public function merchantIdentifier(): string
    {
        return $this->merchantIdentifier;
    }

    public function cofTransactionId(): ?string
    {
        return $this->cofTransactionId;
    }

    public function expiryDate(): ?string
    {
        return $this->expiryDate;
    }

    /**
     * @return array<string, string>
     */
    public function toPlainArray(): array
    {
        $data = [
            'redsys_merchant_identifier' => $this->merchantIdentifier,
        ];

        if ($this->cofTransactionId !== null) {
            $data['redsys_cof_txnid'] = $this->cofTransactionId;
        }

        if ($this->expiryDate !== null) {
            $data['redsys_expiry_date'] = $this->expiryDate;
        }

        return $data;
    }

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return (new RedsysStoredCredentialProtector())->seal($this);
    }

    /**
     * @param array<string, mixed> $binding
     * @return array<string, int|string>
     */
    public function toArrayForBinding(array $binding): array
    {
        return (new RedsysStoredCredentialProtector())->seal($this, $binding);
    }

    /**
     * @return array<string, string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'merchantIdentifier' => '[REDACTED]',
            'cofTransactionId' => $this->cofTransactionId !== null ? '[REDACTED]' : null,
            'expiryDate' => $this->expiryDate,
        ];
    }

    private static function normalizeOptional(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }
}
