<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

interface RedsysCallbackUrlProviderInterface
{
    public function getCallbackUrl(): string;
}
