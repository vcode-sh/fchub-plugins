<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FChubCustomerPortal\FluentCart\PortalApi;
use FChubCustomerPortal\FluentCart\WpRestTransport;
use FluentCart\Api\Resource\CustomerResource;
use PHPUnit\Framework\TestCase;

abstract class ContractTestCase extends TestCase
{
    protected PortalApi $api;
    protected ContractFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new ContractFixture();
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user($this->fixture->userId);
        $this->api = new PortalApi(new WpRestTransport());
    }

    protected function tearDown(): void
    {
        if (isset($this->fixture)) {
            $this->fixture->cleanup();
        }
    }
}
