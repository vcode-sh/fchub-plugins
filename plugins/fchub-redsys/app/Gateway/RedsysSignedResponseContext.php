<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

final class RedsysSignedResponseContext
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        public readonly object $transaction,
        public readonly array $payload,
        public readonly string $responseCode
    ) {
    }
}
