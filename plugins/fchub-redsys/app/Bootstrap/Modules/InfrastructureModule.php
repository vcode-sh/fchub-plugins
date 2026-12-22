<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap\Modules;

use FChubRedsys\Bootstrap\ContainerAwareModule;
use FChubRedsys\Bootstrap\ContainerContract;
use FChubRedsys\Bootstrap\Services;
use FChubRedsys\Support\AdminNotice;

defined('ABSPATH') || exit;

final class InfrastructureModule implements ContainerAwareModule
{
    public function __construct(private readonly ContainerContract $container)
    {
    }

    public function register(): void
    {
        /** @var AdminNotice $notice */
        $notice = $this->container->get(Services::ADMIN_NOTICE);

        add_action('admin_notices', [$notice, 'renderMissingFluentCart']);
    }
}
