<?php

declare(strict_types=1);

namespace FChubRedsys\Subscription;

use FChubRedsys\Gateway\RedsysSettings;
use FChubRedsys\Support\Constants;

final class RedsysRecurringScaffoldGuard
{
    public function __construct(
        private readonly RedsysSettings $settings
    ) {
    }

    public function assertReady(): void
    {
        if (!$this->settings->isActive()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys payment is not activated.', Constants::TEXT_DOMAIN));
        }

        if ($this->settings->get('enable_recurring') !== 'yes') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys recurring payments are not enabled.', Constants::TEXT_DOMAIN));
        }

        if (trim($this->settings->getMerchantCode()) === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys merchant code is required for recurring payments.', Constants::TEXT_DOMAIN));
        }

        if (trim($this->settings->getTerminal()) === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys terminal is required for recurring payments.', Constants::TEXT_DOMAIN));
        }
    }
}
