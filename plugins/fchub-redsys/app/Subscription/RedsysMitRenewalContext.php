<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Rest\RedsysRestConfiguration;
use FChubRedsys\Redirect\RedsysOrderReference;

final class RedsysMitRenewalContext
{
    private readonly ?string $mode;

    private readonly ?string $merchantCode;

    private readonly ?string $terminal;

    private readonly ?string $signatureKey;

    private readonly ?string $signatureKeyFingerprint;

    public function __construct(
        public readonly string $subscriptionReference,
        public readonly string $orderReference,
        public readonly int $amount,
        public readonly string $currency,
        public readonly string $description = '',
        public readonly int $attempt = 1,
        ?string $mode = null,
        ?string $merchantCode = null,
        ?string $terminal = null,
        ?string $signatureKey = null,
        ?string $signatureKeyFingerprint = null
    ) {
        if (trim($subscriptionReference) === '') {
            throw new \InvalidArgumentException('Redsys MIT renewal subscription reference is required.');
        }

        RedsysOrderReference::assertValid($orderReference);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal amount must be positive.');
        }

        if ($attempt <= 0) {
            throw new \InvalidArgumentException('Redsys MIT renewal attempt must be positive.');
        }

        $this->mode = $this->normalizeMode($mode);
        $this->merchantCode = $this->normalizeOptionalNumericIdentifier(
            $merchantCode,
            'Redsys MIT renewal merchant code',
            9
        );
        $this->terminal = $this->normalizeOptionalNumericIdentifier(
            $terminal,
            'Redsys MIT renewal terminal',
            3
        );
        $this->signatureKey = $this->normalizeOptionalString($signatureKey);
        $this->signatureKeyFingerprint = $this->normalizeSignatureKeyFingerprint(
            $signatureKeyFingerprint,
            $this->signatureKey
        );

        $this->assertRuntimeConfigurationConsistency();
    }

    public function mode(): ?string
    {
        return $this->mode;
    }

    public function merchantCode(): ?string
    {
        return $this->merchantCode;
    }

    public function terminal(): ?string
    {
        return $this->terminal;
    }

    public function signatureKey(): ?string
    {
        return $this->signatureKey;
    }

    public function signatureKeyFingerprint(): ?string
    {
        return $this->signatureKeyFingerprint;
    }

    public function hasRuntimeConfiguration(): bool
    {
        return $this->mode !== null
            && $this->merchantCode !== null
            && $this->terminal !== null
            && $this->signatureKey !== null;
    }

    public function restConfiguration(): RedsysRestConfiguration
    {
        if (
            $this->mode === null
            || $this->merchantCode === null
            || $this->terminal === null
            || $this->signatureKey === null
        ) {
            throw new \RuntimeException(
                'Redsys MIT renewal runtime context requires mode, merchant code, terminal, and signature key.'
            );
        }

        return new RedsysRestConfiguration(
            $this->merchantCode,
            $this->terminal,
            $this->signatureKey,
            $this->mode === 'live'
        );
    }

    public function fingerprint(): string
    {
        $encoded = wp_json_encode([
            'subscription_reference' => $this->subscriptionReference,
            'order_reference' => $this->orderReference,
            'amount' => $this->amount,
            'currency' => strtoupper($this->currency),
            'description' => $this->description,
            'attempt' => $this->attempt,
            'mode' => $this->mode,
            'merchant_code' => $this->merchantCode,
            'terminal' => $this->terminal,
            'signature_key_fingerprint' => $this->signatureKeyFingerprint,
        ], JSON_UNESCAPED_SLASHES);

        if (!is_string($encoded)) {
            throw new \RuntimeException('Failed to encode Redsys MIT renewal context fingerprint.');
        }

        return hash('sha256', $encoded);
    }

    public function withAttempt(int $attempt, ?string $orderReference = null): self
    {
        if ($orderReference === null) {
            $orderReference = $attempt === $this->attempt
                ? $this->orderReference
                : $this->deriveRetryOrderReference($attempt);
        }

        return new self(
            $this->subscriptionReference,
            $orderReference,
            $this->amount,
            $this->currency,
            $this->description,
            $attempt,
            $this->mode,
            $this->merchantCode,
            $this->terminal,
            $this->signatureKey,
            $this->signatureKeyFingerprint
        );
    }

    /**
     * @return array<string, int|string|null>
     */
    public function __debugInfo(): array
    {
        return [
            'subscriptionReference' => $this->subscriptionReference,
            'orderReference' => $this->orderReference,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'description' => $this->description,
            'attempt' => $this->attempt,
            'mode' => $this->mode,
            'merchantCode' => $this->merchantCode,
            'terminal' => $this->terminal,
            'signatureKey' => $this->signatureKey !== null ? '[REDACTED]' : null,
            'signatureKeyFingerprint' => $this->signatureKeyFingerprint,
        ];
    }

    private function deriveRetryOrderReference(int $attempt): string
    {
        $seed = $this->subscriptionReference . '|' . $this->orderReference;
        $candidate = RedsysOrderReference::fromTransaction($seed, $this->subscriptionReference, $attempt);

        if ($candidate === $this->orderReference) {
            $candidate = RedsysOrderReference::fromTransaction($seed . '|retry', $this->subscriptionReference, $attempt);
        }

        return $candidate;
    }

    private function normalizeMode(?string $mode): ?string
    {
        if ($mode === null) {
            return null;
        }

        $normalized = strtolower(trim($mode));
        if ($normalized === '') {
            return null;
        }

        if (!in_array($normalized, ['test', 'live'], true)) {
            throw new \InvalidArgumentException('Redsys MIT renewal mode must be either test or live.');
        }

        return $normalized;
    }

    private function normalizeOptionalString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim($value);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeSignatureKeyFingerprint(?string $fingerprint, ?string $signatureKey): ?string
    {
        if ($signatureKey !== null) {
            return hash('sha256', $signatureKey);
        }

        $fingerprint = $this->normalizeOptionalString($fingerprint);
        if ($fingerprint === null) {
            return null;
        }

        $fingerprint = strtolower($fingerprint);
        if (preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1) {
            throw new \InvalidArgumentException(
                'Redsys MIT renewal runtime context requires a valid signature key fingerprint.'
            );
        }

        return $fingerprint;
    }

    private function normalizeOptionalNumericIdentifier(
        ?string $value,
        string $label,
        int $maxDigits
    ): ?string {
        $normalized = $this->normalizeOptionalString($value);
        if ($normalized === null) {
            return null;
        }

        if (preg_match('/^\d{1,' . $maxDigits . '}$/', $normalized) !== 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Validation exception message only; not direct HTML output.
            throw new \InvalidArgumentException($label . ' must be 1 to ' . $maxDigits . ' digits.');
        }

        return $normalized;
    }

    private function assertRuntimeConfigurationConsistency(): void
    {
        $providedCount = 0;

        foreach ([$this->mode, $this->merchantCode, $this->terminal, $this->signatureKey] as $value) {
            if ($value !== null) {
                $providedCount++;
            }
        }

        if ($providedCount === 0 || $providedCount === 3 || $providedCount === 4) {
            if (
                $providedCount === 3
                && ($this->mode === null || $this->merchantCode === null || $this->terminal === null)
            ) {
                throw new \InvalidArgumentException(
                    'Redsys MIT renewal runtime context requires mode, merchant code, terminal, and signature key.'
                );
            }

            return;
        }

        throw new \InvalidArgumentException(
            'Redsys MIT renewal runtime context requires mode, merchant code, terminal, and signature key.'
        );
    }
}
