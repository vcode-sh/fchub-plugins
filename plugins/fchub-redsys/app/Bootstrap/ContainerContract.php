<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap;

interface ContainerContract
{
    public function set(string $id, \Closure $factory): void;

    public function get(string $id): mixed;

    public function has(string $id): bool;
}
