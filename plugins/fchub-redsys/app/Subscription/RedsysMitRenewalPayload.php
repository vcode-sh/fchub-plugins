<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

final class RedsysMitRenewalPayload
{
    /**
     * @param array<string, string> $merchantParameters
     * @param array<string, string> $metadata
     */
    public function __construct(
        private readonly array $merchantParameters,
        private readonly array $metadata
    ) {
    }

    /**
     * @return array<string, string>
     */
    public function merchantParameters(): array
    {
        return $this->merchantParameters;
    }

    /**
     * @return array<string, string>
     */
    public function metadata(): array
    {
        return $this->metadata;
    }
}
