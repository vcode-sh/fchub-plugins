<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

final class RedsysGatewayScaffoldResponses
{
    /**
     * @return array{status: string, message: string}
     */
    public static function settingsSaved(): array
    {
        return [
            'status' => 'success',
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Central text-domain constant is intentional in this plugin.
            'message' => __('Settings saved successfully.', Constants::TEXT_DOMAIN),
        ];
    }
}
