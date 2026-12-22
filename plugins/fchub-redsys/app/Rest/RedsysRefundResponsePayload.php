<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRefundResponsePayload
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly string $orderReference,
        public readonly int $amount,
        public readonly string $currency,
        public readonly string $responseCode,
        public readonly string $merchantCode,
        public readonly string $terminal,
        public readonly ?string $authorisationCode,
        public readonly array $payload
    ) {
    }
}
