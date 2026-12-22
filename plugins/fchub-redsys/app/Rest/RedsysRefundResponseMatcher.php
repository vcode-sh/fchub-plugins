<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRefundResponseMatcher
{
    public function __construct(private readonly RedsysRestConfiguration $configuration)
    {
    }

    public function assertMatches(RedsysRefundRequest $request, RedsysRefundResponsePayload $payload): void
    {
        if ($payload->orderReference !== $request->orderReference()) {
            throw new RedsysRestResponseException('Redsys refund response order reference does not match the request.');
        }

        if ($payload->amount !== $request->amount()) {
            throw new RedsysRestResponseException('Redsys refund response amount does not match the request.');
        }

        if ($this->normalizeNumericIdentifier($payload->currency) !== $this->normalizeNumericIdentifier($request->currency())) {
            throw new RedsysRestResponseException('Redsys refund response currency does not match the request.');
        }

        if ($this->normalizeNumericIdentifier($payload->merchantCode) !== $this->normalizeNumericIdentifier($this->configuration->merchantCode())) {
            throw new RedsysRestResponseException('Redsys refund response merchant code does not match the configuration.');
        }

        if ($this->normalizeNumericIdentifier($payload->terminal) !== $this->normalizeNumericIdentifier($this->configuration->terminal())) {
            throw new RedsysRestResponseException('Redsys refund response terminal does not match the configuration.');
        }
    }

    private function normalizeNumericIdentifier(string $value): string
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
            throw new RedsysRestResponseException('Redsys response field expected a numeric identifier.');
        }

        $normalized = ltrim($value, '0');

        return $normalized === '' ? '0' : $normalized;
    }
}
