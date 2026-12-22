<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Constants;

final class RedsysCheckoutConfigurationValidator
{
    public function __construct(private readonly RedsysSettings $settings)
    {
    }

    public function assertReady(?string $mode = null): void
    {
        if (!$this->settings->isActive()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys payment is not activated.', Constants::TEXT_DOMAIN));
        }

        if ($this->settings->getMerchantCodeForMode($mode) === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys merchant code is required.', Constants::TEXT_DOMAIN));
        }

        if ($this->settings->getTerminalForMode($mode) === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys terminal is required.', Constants::TEXT_DOMAIN));
        }

        if ($this->settings->getSignatureKeyForMode($mode) === '') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped,WordPress.WP.I18n.NonSingularStringLiteralDomain -- This is translated exception text, not direct HTML output, and the plugin intentionally uses a shared text-domain constant.
            throw new \RuntimeException(__('Redsys signature key is required.', Constants::TEXT_DOMAIN));
        }
    }
}
