<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Redirect\RedsysOrderReference;

final class RedsysRefundContext
{
    private readonly string $orderReference;
    private readonly string $mode;
    private readonly string $merchantCode;
    private readonly string $terminal;
    private readonly ?string $signatureKeyFingerprint;

    public function __construct(
        string $orderReference,
        string $mode,
        string $merchantCode,
        string $terminal,
        ?string $signatureKeyFingerprint = null
    ) {
        $orderReference = trim($orderReference);
        RedsysOrderReference::assertValid($orderReference);

        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['test', 'live'], true)) {
            throw new \InvalidArgumentException('Redsys refund mode must be either test or live.');
        }

        $merchantCode = trim($merchantCode);
        if ($merchantCode === '' || preg_match('/^\d{1,9}$/', $merchantCode) !== 1) {
            throw new \InvalidArgumentException('Redsys merchant code must be 1 to 9 digits.');
        }

        $terminal = trim($terminal);
        if ($terminal === '' || preg_match('/^\d{1,3}$/', $terminal) !== 1) {
            throw new \InvalidArgumentException('Redsys terminal must be 1 to 3 digits.');
        }

        $this->orderReference = $orderReference;
        $this->mode = $mode;
        $this->merchantCode = $merchantCode;
        $this->terminal = $terminal;
        $this->signatureKeyFingerprint = $this->normalizeSignatureKeyFingerprint($signatureKeyFingerprint);
    }

    public function orderReference(): string
    {
        return $this->orderReference;
    }

    public function mode(): string
    {
        return $this->mode;
    }

    public function merchantCode(): string
    {
        return $this->merchantCode;
    }

    public function terminal(): string
    {
        return $this->terminal;
    }

    public function signatureKeyFingerprint(): ?string
    {
        return $this->signatureKeyFingerprint;
    }

    private function normalizeSignatureKeyFingerprint(?string $value): ?string
    {
        $value = trim((string) $value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/^[a-f0-9]{64}$/i', $value) !== 1) {
            throw new \InvalidArgumentException('Redsys signature key fingerprint must be a 64-character hex string.');
        }

        return strtolower($value);
    }
}
