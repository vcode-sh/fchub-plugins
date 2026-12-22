<?php

declare(strict_types=1);

namespace FChubRedsys\Rest;

final class RedsysRestHttpResponse
{
    public function __construct(
        private readonly int $statusCode,
        private readonly string $body
    ) {
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function body(): string
    {
        return $this->body;
    }
}
