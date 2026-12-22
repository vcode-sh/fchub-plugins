<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Domain\Config;

final readonly class PlanConfigValidationResult
{
    /**
     * @param list<PlanConfigValidationError> $errors
     */
    public function __construct(
        private PlanConfig $config,
        private array $errors,
    ) {
    }

    public function valid(): bool
    {
        return $this->errors === [];
    }

    public function config(): PlanConfig
    {
        return $this->config;
    }

    /**
     * @return list<PlanConfigValidationError>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * @return list<string>
     */
    public function errorCodes(): array
    {
        return array_map(static fn (PlanConfigValidationError $error): string => $error->code(), $this->errors);
    }

    public function hasError(string $code): bool
    {
        return in_array($code, $this->errorCodes(), true);
    }
}
