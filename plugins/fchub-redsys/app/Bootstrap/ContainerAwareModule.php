<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap;

interface ContainerAwareModule extends ModuleContract
{
    public function __construct(ContainerContract $container);
}
