<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

final readonly class PlanConfigValidationError
{
    public function __construct(
        private string $code,
        private string $path,
        private string $message,
    ) {
    }

    public function code(): string
    {
        return $this->code;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function message(): string
    {
        return $this->message;
    }
}
