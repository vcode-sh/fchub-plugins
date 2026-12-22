<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\FluentCart\CheckoutLineItemDisplayHooks;

final class CheckoutDisplayModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        if (! defined('FLUENTCART_VERSION')) {
            return;
        }

        $hooks = $container->get(CheckoutLineItemDisplayHooks::class);
        if (! $hooks instanceof CheckoutLineItemDisplayHooks) {
            throw new \RuntimeException('Checkout line item display hooks are not registered.');
        }

        $hooks->register();

        add_action('wp_enqueue_scripts', static function (): void {
            if (is_admin()) {
                return;
            }

            wp_register_style(
                'fchub-payment-plans-checkout-display',
                FCHUB_PAYMENT_PLANS_URL . 'assets/frontend/checkout-display.css',
                [],
                FCHUB_PAYMENT_PLANS_VERSION,
            );

            if (self::isCheckoutDisplayPage()) {
                wp_enqueue_style('fchub-payment-plans-checkout-display');
            }
        });
    }

    private static function isCheckoutDisplayPage(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['fluent-cart'])) {
            return true;
        }

        $templateService = '\\FluentCart\\App\\Services\\TemplateService';
        if (class_exists($templateService) && is_callable([$templateService, 'getCurrentFcPageType'])) {
            $pageType = $templateService::getCurrentFcPageType();

            return in_array($pageType, ['checkout', 'cart', 'order_review'], true);
        }

        return false;
    }
}
