<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FChubCustomerPortal\FluentCart\AdmissionState;
use FChubCustomerPortal\FluentCart\PortalGate;
use FluentCart\Api\Resource\CustomerResource;

final class PortalGateContractTest extends ContractTestCase
{
    public function testInstalledFluentCartIsCompatible(): void
    {
        self::assertNull(PortalGate::fromRuntime()->incompatibility());
    }

    public function testSyntheticLinkedCustomerIsAdmitted(): void
    {
        self::assertSame(AdmissionState::Admitted, PortalGate::fromRuntime()->admit()->state);
    }

    public function testLoggedOutVisitorGetsFluentCartsLoginMarkup(): void
    {
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user(0);
        $admission = PortalGate::fromRuntime()->admit();
        self::assertSame(AdmissionState::LoggedOut, $admission->state);
        self::assertStringContainsString('fct_auth_wrap', $admission->html);
    }
}
