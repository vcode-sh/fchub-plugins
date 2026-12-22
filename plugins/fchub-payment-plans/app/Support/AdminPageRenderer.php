<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class AdminPageRenderer
{
    public function __construct(
        private readonly AdminAssets $assets = new AdminAssets(),
        private readonly AdminFallbackRenderer $fallback = new AdminFallbackRenderer(),
    ) {
    }

    public function render(): void
    {
        if (! current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to manage payment plans.', Constants::TEXT_DOMAIN));
        }

        echo '<div class="wrap">';
        if ($this->assets->hasBuild()) {
            $this->renderApplicationShell();
        } else {
            $this->fallback->render();
        }

        echo '</div>';
    }

    private function renderApplicationShell(): void
    {
        echo '<div id="fchub-payment-plans-admin" data-plugin-version="' . esc_attr(FCHUB_PAYMENT_PLANS_VERSION) . '"></div>';
        echo '<noscript><p>' . esc_html__(
            'Payment Plans needs JavaScript for the admin app. If that is unwelcome theatre today, rebuild the assets or use the fallback form.',
            Constants::TEXT_DOMAIN
        ) . '</p></noscript>';
    }
}
