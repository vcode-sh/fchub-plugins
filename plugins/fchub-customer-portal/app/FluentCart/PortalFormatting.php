<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

use FChubCustomerPortal\Domain\Data\Money;
use FluentCart\App\Helpers\Helper;

defined('ABSPATH') || exit;

/** FluentCart storage amounts always use /100; its currency settings own display precision. */
final readonly class PortalFormatting
{
    public function money(Money $money): string
    {
        return html_entity_decode((string) Helper::toDecimal($money->minor, true, $money->currency), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
