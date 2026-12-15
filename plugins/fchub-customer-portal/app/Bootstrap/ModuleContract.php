<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Bootstrap;

defined('ABSPATH') || exit;

/** A unit of plugin wiring: the only place hooks are added. */
interface ModuleContract
{
    public function register(): void;
}
