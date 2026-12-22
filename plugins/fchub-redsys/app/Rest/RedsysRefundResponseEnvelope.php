<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRefundResponseEnvelope
{
    public function __construct(
        public readonly string $signatureVersion,
        public readonly string $merchantParameters,
        public readonly string $signature
    ) {
    }
}
