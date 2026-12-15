<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\FluentCart;

use FChubCustomerPortal\Domain\Data\Money;
use FChubCustomerPortal\FluentCart\PortalFormatting;
use FluentCart\App\Helpers\Helper;
use PHPUnit\Framework\TestCase;

final class PortalFormattingTest extends TestCase
{
    public function testDelegatesStoredAmountUnscaledAndDecodesCurrencyEntities(): void
    {
        Helper::$moneyCalls = [];
        Helper::$formatted = '&yen; 12';
        self::assertSame('¥ 12', (new PortalFormatting())->money(new Money(1234, 'JPY')));
        self::assertSame([[1234, true, 'JPY']], Helper::$moneyCalls);
        Helper::$moneyCalls = [];
        Helper::$formatted = '&euro; 12.34';
    }
}
