<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap;

interface ModuleContract
{
    public function services(ServiceContainer $container): void;

    public function register(ServiceContainer $container): void;
}
