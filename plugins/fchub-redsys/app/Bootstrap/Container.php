<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap;

final class Container implements ContainerContract
{
    /** @var array<string, \Closure> */
    private array $factories = [];

    /** @var array<string, mixed> */
    private array $resolved = [];

    public function set(string $id, \Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->resolved[$id]);
    }

    public function get(string $id): mixed
    {
        if (array_key_exists($id, $this->resolved)) {
            return $this->resolved[$id];
        }

        if (!array_key_exists($id, $this->factories)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Container exception message only; not direct HTML output.
            throw new \RuntimeException("Service not found: {$id}");
        }

        return $this->resolved[$id] = ($this->factories[$id])($this);
    }

    public function has(string $id): bool
    {
        return array_key_exists($id, $this->factories);
    }
}
