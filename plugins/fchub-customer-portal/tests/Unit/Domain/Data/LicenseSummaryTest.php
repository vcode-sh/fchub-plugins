<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Domain\Data;

use FChubCustomerPortal\Domain\Data\Fields;
use FChubCustomerPortal\Domain\Data\LicenseSummary;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use PHPUnit\Framework\TestCase;

final class LicenseSummaryTest extends TestCase
{
    public function testOptionalStringsAndUnrestrictedActivationLimitSurvive(): void
    {
        $row = ApiFixtures::licenseRow();
        $license = LicenseSummary::fromApi(Fields::of($row, 'license'));
        self::assertSame('', $license->subtitle);
        self::assertSame('', $license->expiration);
        self::assertSame(2, $license->activationCount);
        self::assertSame(0, $license->activationLimit);
        $row['expiration_date'] = 'lifetime';
        $row['status'] = 'Human status';
        $license = LicenseSummary::fromApi(Fields::of($row, 'license'));
        self::assertSame('lifetime', $license->expiration);
        self::assertSame('Human status', $license->status);
    }
}
