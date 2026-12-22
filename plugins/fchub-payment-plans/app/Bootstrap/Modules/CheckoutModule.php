<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\LazyHooks;
use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\FluentCart\BalanceOrderStock;
use FChubPaymentPlans\FluentCart\BalanceSettlementCompatibilityHooks;
use FChubPaymentPlans\FluentCart\CheckoutPaymentMethodGateHooks;
use FChubPaymentPlans\FluentCart\CheckoutProjectionHooks;
use FChubPaymentPlans\FluentCart\CustomerDashboardHooks;
use FChubPaymentPlans\FluentCart\CustomerMergeHooks;
use FChubPaymentPlans\FluentCart\CustomerPortalEndpoint;
use FChubPaymentPlans\FluentCart\DashboardStatsHooks;
use FChubPaymentPlans\FluentCart\DepositScheduleHooks;
use FChubPaymentPlans\FluentCart\GuestBalanceReceiptHooks;
use FChubPaymentPlans\FluentCart\NativeBalancePaymentHooks;
use FChubPaymentPlans\FluentCart\NativeRenewalHooks;
use FChubPaymentPlans\FluentCart\OrderEmailEntitlementsHooks;
use FChubPaymentPlans\FluentCart\OrderWidgets;
use FChubPaymentPlans\FluentCart\ScheduleRuntimeHooks;
use FChubPaymentPlans\Support\Constants;

final class CheckoutModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
        $container->set(
            CheckoutPaymentMethodGateHooks::class,
            static fn (): CheckoutPaymentMethodGateHooks => new CheckoutPaymentMethodGateHooks(),
        );
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        if (! defined('FLUENTCART_VERSION')) {
            return;
        }

        $this->registerCheckoutAndScheduleHooks($container);
        $this->registerWidgetAndPortalHooks($container);
        $this->registerCompatibilityAndOptionalHooks($container);
        $this->registerAssetHooks();
    }

    private function registerCheckoutAndScheduleHooks(ServiceContainer $container): void
    {
        LazyHooks::action($container, 'fluent_cart/cart/cart_data_items_updated', CheckoutProjectionHooks::class, 'syncCartItems', 8, 1);
        LazyHooks::filter(
            $container,
            'fluent_cart/checkout_active_payment_methods',
            CheckoutPaymentMethodGateHooks::class,
            'beforeFilterPaymentMethods',
            5,
            2,
        );
        LazyHooks::filter(
            $container,
            'fluent_cart/checkout_active_payment_methods',
            CheckoutPaymentMethodGateHooks::class,
            'afterFilterPaymentMethods',
            15,
            2,
        );
        LazyHooks::filter($container, 'fluent_cart/checkout/before_patch_checkout_data', CheckoutProjectionHooks::class, 'patchCheckoutData', 5, 2);
        LazyHooks::filter($container, 'fluent_cart/checkout/after_patch_checkout_data_fragments', CheckoutProjectionHooks::class, 'appendDisclosureFragment', 20, 2);
        LazyHooks::filter($container, 'fluent_cart/checkout/validate_before_process', CheckoutProjectionHooks::class, 'validateCheckout', 20, 2);
        LazyHooks::filter($container, 'fluent_cart/coupon/can_use_coupon', CheckoutProjectionHooks::class, 'filterCanUseCoupon', 20, 2);
        LazyHooks::action($container, 'fluent_cart/checkout/before_summary_total', CheckoutProjectionHooks::class, 'renderCheckoutSummary', 20, 1);

        LazyHooks::action($container, 'fluent_cart/order/after_items_calculated', DepositScheduleHooks::class, 'captureDraftOrder', 20, 1);
        LazyHooks::action($container, 'fluent_cart/order_paid_done', DepositScheduleHooks::class, 'handlePaidDeposit', 20, 1);
        LazyHooks::action($container, 'fluent_cart/subscription_activated', DepositScheduleHooks::class, 'handleSubscriptionActivated', 20, 1);
        LazyHooks::action($container, 'fluent_cart/order_canceled', DepositScheduleHooks::class, 'handleDepositCanceled', 20, 1);
        LazyHooks::action($container, 'fluent_cart/order_status_changed_to_canceled', DepositScheduleHooks::class, 'handleDepositCanceled', 20, 1);
        LazyHooks::action($container, 'fluent_cart/order_fully_refunded', DepositScheduleHooks::class, 'handleDepositRefunded', 20, 1);
        LazyHooks::action($container, 'fluent_cart/order_partially_refunded', DepositScheduleHooks::class, 'handleDepositPartiallyRefunded', 20, 1);

        LazyHooks::action($container, 'fluent_cart_action_custom_checkout', NativeBalancePaymentHooks::class, 'guardCustomCheckoutLink', 5, 1);
        LazyHooks::filter($container, 'fluent_cart/checkout/validate_before_process', NativeBalancePaymentHooks::class, 'refuseClosedPlanCheckout', 15, 1);
        LazyHooks::action($container, 'fluent_cart/order_paid_done', NativeBalancePaymentHooks::class, 'handlePaidBalanceOrder', 30, 1);
        LazyHooks::action($container, 'fluent_cart/order_fully_refunded', NativeBalancePaymentHooks::class, 'handleRefundedBalanceOrder', 20, 1);
        // Every event on which FluentCart moves stock, before FluentCart does so at priority 10.
        foreach (['order_created', 'order_paid', 'order_status_changed', 'shipping_status_changed', 'order_refunded'] as $stockEvent) {
            LazyHooks::action($container, 'fluent_cart/' . $stockEvent, BalanceOrderStock::class, 'keepUnits', 5, 1);
        }

        LazyHooks::action($container, Constants::ACTION_PROCESS_DUE, ScheduleRuntimeHooks::class, 'processDueSchedule', 10, 1);
        LazyHooks::action($container, Constants::ACTION_SEND_REMINDER, ScheduleRuntimeHooks::class, 'sendReminder', 10, 3);
        LazyHooks::action($container, Constants::ACTION_PROCESS_RETRY, ScheduleRuntimeHooks::class, 'processRetry', 10, 1);

        LazyHooks::action($container, 'fluent_cart/subscription_renewed', NativeRenewalHooks::class, 'handleRenewed', 20, 1);
        LazyHooks::action($container, 'fluent_cart/subscription_canceled', NativeRenewalHooks::class, 'handleCanceled', 20, 1);
        LazyHooks::action($container, 'fluent_cart/subscription_eot', NativeRenewalHooks::class, 'handleEot', 20, 1);
        LazyHooks::action($container, 'fluent_cart/subscription_expired_validity', NativeRenewalHooks::class, 'handleExpired', 20, 1);
        LazyHooks::action($container, 'fluent_cart/payments/subscription_expired', NativeRenewalHooks::class, 'handleExpired', 20, 1);
        LazyHooks::action($container, 'fluent_cart/subscription_renewal_failed', NativeRenewalHooks::class, 'handleFailing', 20, 1);
        LazyHooks::action($container, 'fluent_cart/payments/subscription_expiring', NativeRenewalHooks::class, 'handleFailing', 20, 1);
        LazyHooks::action($container, 'fluent_cart/subscription_past_due', NativeRenewalHooks::class, 'handleFailing', 20, 1);
        LazyHooks::action($container, 'fluent_cart/payments/subscription_failing', NativeRenewalHooks::class, 'handleFailing', 20, 1);
    }

    private function registerWidgetAndPortalHooks(ServiceContainer $container): void
    {
        add_action('init', static function () use ($container): void {
            $container->get(CustomerPortalEndpoint::class)->register();
        }, 20);

        LazyHooks::filter($container, 'fluent_cart/widgets/single_order_page_main', OrderWidgets::class, 'singleOrderPageMain', 20, 2);
        LazyHooks::filter($container, 'fluent_cart/widgets/customer_page_main', OrderWidgets::class, 'customerPageMain', 20, 2);
        LazyHooks::filter($container, 'fluent_cart/widgets/single_subscription_page', OrderWidgets::class, 'singleSubscriptionPage', 20, 2);
        LazyHooks::filter($container, 'fluent_cart/widgets/single_product_page', OrderWidgets::class, 'singleProductPage', 20, 2);
        LazyHooks::filter(
            $container,
            'fluent_cart/customer/order_details_section_parts',
            OrderWidgets::class,
            'customerOrderDetailsSectionParts',
            20,
            2,
        );

        LazyHooks::action($container, 'fluent_cart/receipt/thank_you/after_order_items', GuestBalanceReceiptHooks::class, 'render', 20, 1);
    }

    private function registerCompatibilityAndOptionalHooks(ServiceContainer $container): void
    {
        LazyHooks::filter($container, 'fluent_cart/order/expected_license_count', BalanceSettlementCompatibilityHooks::class, 'expectedLicenseCount', 99, 2);
        LazyHooks::filter($container, 'fluent_cart/licensing/license_create_data', BalanceSettlementCompatibilityHooks::class, 'blockLicenseCreation', 1, 2);
        LazyHooks::filter($container, 'fluent_cart/single_order_downloads', BalanceSettlementCompatibilityHooks::class, 'filterDownloads', 99, 2);
        LazyHooks::filter($container, 'fluent_cart/product_download/can_be_downloaded', BalanceSettlementCompatibilityHooks::class, 'blockSettlementDownloads', 99, 2);
        LazyHooks::filter($container, 'fluent_cart/order/view', BalanceSettlementCompatibilityHooks::class, 'filterOrderView', 99, 2);

        if ($container->has(CustomerDashboardHooks::class)) {
            LazyHooks::filter($container, 'fluent_cart/customer_dashboard_data', CustomerDashboardHooks::class, 'appendDashboardCallout', 20, 2);
            LazyHooks::filter($container, 'fluent_cart/customer/subscription_details_section_parts', CustomerDashboardHooks::class, 'appendSubscriptionNote', 20, 2);
        }

        if ($container->has(OrderEmailEntitlementsHooks::class)) {
            LazyHooks::action($container, 'fluent_cart/email/order_entitlements', OrderEmailEntitlementsHooks::class, 'render', 20, 1);
        }

        if ($container->has(DashboardStatsHooks::class)) {
            LazyHooks::filter($container, 'fluent_cart/dashboard_stats', DashboardStatsHooks::class, 'appendPendingBalancesStat', 20, 1);
            LazyHooks::filter($container, 'fluent_cart/admin_notices', DashboardStatsHooks::class, 'appendAttentionNotice', 20, 1);
        }

        if ($container->has(CustomerMergeHooks::class)) {
            LazyHooks::filter($container, 'fluent_cart/customer/recovery_transaction_tables', CustomerMergeHooks::class, 'registerTransactionTable', 20, 1);
            LazyHooks::action($container, 'fluent_cart/customer_resources_moved', CustomerMergeHooks::class, 'moveCustomerSchedules', 20, 1);
        }
    }

    private function registerAssetHooks(): void
    {
        add_action('fluent_cart/checkout/before_summary_total', static function (mixed $context = null): void {
            $cart = is_array($context) ? ($context['cart'] ?? null) : null;
            $checkoutData = is_object($cart) && isset($cart->checkout_data) && is_array($cart->checkout_data)
                ? $cart->checkout_data
                : [];

            if (is_array($checkoutData['fchub_payment_plan'] ?? null)) {
                wp_enqueue_style('fchub-payment-plans-checkout-display');
            }
        }, 15, 1);

        add_action('fluent_cart/receipt/thank_you/after_order_items', static function (): void {
            wp_enqueue_style('fchub-payment-plans-frontend');
        }, 15, 0);

        add_action('wp_enqueue_scripts', static function (): void {
            if (is_admin()) {
                return;
            }

            wp_register_style(
                'fchub-payment-plans-frontend',
                FCHUB_PAYMENT_PLANS_URL . 'assets/frontend/customer-panels.css',
                [],
                FCHUB_PAYMENT_PLANS_VERSION,
            );

            if (self::isCustomerPanelPage()) {
                wp_enqueue_style('fchub-payment-plans-frontend');
            }
        });

        add_action('admin_enqueue_scripts', static function (): void {
            if (! self::isFluentCartAdminPage()) {
                return;
            }

            wp_enqueue_style(
                'fchub-payment-plans-frontend',
                FCHUB_PAYMENT_PLANS_URL . 'assets/frontend/customer-panels.css',
                [],
                FCHUB_PAYMENT_PLANS_VERSION,
            );
        });
    }

    private static function isFluentCartAdminPage(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (! isset($_GET['page'])) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return sanitize_key((string) wp_unslash($_GET['page'])) === 'fluent-cart';
    }

    private static function isCustomerPanelPage(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['fluent-cart'])) {
            return true;
        }

        $templateService = '\\FluentCart\\App\\Services\\TemplateService';
        if (class_exists($templateService) && is_callable([$templateService, 'getCurrentFcPageType'])) {
            $pageType = $templateService::getCurrentFcPageType();

            return in_array($pageType, ['customer_dashboard', 'receipt', 'order_review'], true);
        }

        return false;
    }
}
