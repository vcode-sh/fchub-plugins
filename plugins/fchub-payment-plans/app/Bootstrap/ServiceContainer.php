<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap;

final class ServiceContainer
{
    /** @var array<string, \Closure(): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /**
     * @param \Closure(): object $factory
     */
    public function set(string $id, \Closure $factory): void
    {
        $this->factories[$id] = $factory;
        unset($this->instances[$id]);
    }

    public function has(string $id): bool
    {
        return isset($this->factories[$id]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    public function get(string $id): object
    {
        if (isset($this->instances[$id])) {
            $instance = $this->instances[$id];

            if (! $instance instanceof $id) {
                throw new \RuntimeException(sprintf('Service "%s" resolved to an invalid instance.', $id));
            }

            return $instance;
        }

        if (! isset($this->factories[$id])) {
            throw new \RuntimeException(sprintf('Service "%s" is not registered.', $id));
        }

        $instance = ($this->factories[$id])();
        if (! $instance instanceof $id) {
            throw new \RuntimeException(sprintf('Service "%s" factory returned an invalid instance.', $id));
        }

        $this->instances[$id] = $instance;

        return $instance;
    }
}
