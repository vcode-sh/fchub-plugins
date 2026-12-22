<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\LazyHooks;
use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\FluentCart\AdminTableViewsHooks;
use FChubPaymentPlans\FluentCart\EmailNotificationsRegistry;
use FChubPaymentPlans\FluentCart\PaymentPlanSmartCodes;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\MoneyFormatter;

/**
 * Wires FluentCart 2.3.5 native integrations: email notifications registry,
 * {{payment_plan.*}} SmartCodes, and Orders/Products admin saved views & filters.
 */
final class FluentCartIntegrationModule implements ModuleContract
{
    #[\Override]
    public function services(ServiceContainer $container): void
    {
        $container->set(EmailNotificationsRegistry::class, static fn (): EmailNotificationsRegistry => new EmailNotificationsRegistry(
            $container->get(MoneyFormatter::class),
            $container->get(Clock::class),
        ));

        $container->set(PaymentPlanSmartCodes::class, static fn (): PaymentPlanSmartCodes => new PaymentPlanSmartCodes(
            $container->get(ScheduleRepository::class),
            $container->get(BalanceOrderLinkService::class),
            $container->get(MoneyFormatter::class),
        ));

        $container->set(AdminTableViewsHooks::class, static fn (): AdminTableViewsHooks => new AdminTableViewsHooks());
    }

    #[\Override]
    public function register(ServiceContainer $container): void
    {
        if (! defined('FLUENTCART_VERSION')) {
            return;
        }

        LazyHooks::filter($container, 'fluent_cart/email_notifications', EmailNotificationsRegistry::class, 'registerNotifications', 10, 1);
        LazyHooks::filter($container, 'fluent_cart/email/template_view_path', EmailNotificationsRegistry::class, 'resolveTemplateViewPath', 10, 2);
        LazyHooks::filter($container, 'fluent_cart/email/preview_data', EmailNotificationsRegistry::class, 'injectPreviewData', 10, 2);

        LazyHooks::filter($container, 'fluent_cart/editor_shortcodes', PaymentPlanSmartCodes::class, 'registerEditorShortcodes', 10, 1);
        LazyHooks::filter($container, 'fluent_cart/confirmation_shortcodes', PaymentPlanSmartCodes::class, 'registerConfirmationShortcodes', 10, 2);
        LazyHooks::filter($container, 'fluent_cart/smartcode_fallback', PaymentPlanSmartCodes::class, 'resolveFallback', 10, 2);

        LazyHooks::filter($container, 'fluent_cart/admin_table_saved_views', AdminTableViewsHooks::class, 'registerSavedViews', 10, 2);
        LazyHooks::filter($container, 'fluent_cart/filter_resolve_saved_view', AdminTableViewsHooks::class, 'resolveSavedView', 10, 2);
        LazyHooks::filter($container, 'fluent_cart/orders_list_filter_query', AdminTableViewsHooks::class, 'filterOrdersQuery', 10, 2);
        LazyHooks::filter($container, 'fluent_cart/products_list_filter_query', AdminTableViewsHooks::class, 'filterProductsQuery', 10, 2);
        LazyHooks::filter($container, 'fluent_cart/orders_filter_options', AdminTableViewsHooks::class, 'registerOrderFilterOptions', 10, 1);
    }
}
