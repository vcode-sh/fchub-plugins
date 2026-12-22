<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\AutomaticCollection;

class MatrixGateway
{
    /** @var list<string> */
    private array $checks = [];

    /**
     * @param array<string, bool> $capabilities
     */
    public function __construct(
        private array $capabilities,
        private bool $enabled = true,
        private string $title = '',
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function has(string $feature): bool
    {
        $this->checks[] = $feature;

        return $this->capabilities[$feature] ?? false;
    }

    /**
     * @return list<string>
     */
    public function featureChecks(): array
    {
        return $this->checks;
    }

    public function getMeta(string $key): string
    {
        return $key === 'title' ? $this->title : '';
    }
}
