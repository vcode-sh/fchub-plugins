<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap;

use FChubPaymentPlans\Domain\Config\PlanConfigValidator;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityMatrix;
use FChubPaymentPlans\Domain\AutomaticCollection\GatewayCapabilityResolver;
use FChubPaymentPlans\Domain\AutomaticCollection\NativeRenewalTracker;
use FChubPaymentPlans\Domain\Balance\BalanceOrderLinkService;
use FChubPaymentPlans\Domain\Balance\BalanceOrderSchedulePolicy;
use FChubPaymentPlans\Domain\Balance\BalanceCompletionService;
use FChubPaymentPlans\Domain\Balance\NativeBalanceOrderFactory;
use FChubPaymentPlans\Domain\Balance\NativeBalancePaymentLinkGuard;
use FChubPaymentPlans\Domain\Checkout\CartPlanDetector;
use FChubPaymentPlans\Domain\Checkout\CartProjection;
use FChubPaymentPlans\Domain\Checkout\ProductPlanResolver;
use FChubPaymentPlans\Domain\Checkout\QuoteCalculator;
use FChubPaymentPlans\Domain\DueDate\DueDateResolver;
use FChubPaymentPlans\Domain\Config\MerchantTextResolver;
use FChubPaymentPlans\Domain\I18n\AttemptStatusLabelProvider;
use FChubPaymentPlans\Domain\I18n\CollectionModeLabelProvider;
use FChubPaymentPlans\Domain\I18n\GatewayCapabilityLabelProvider;
use FChubPaymentPlans\Domain\I18n\StatusLabelProvider;
use FChubPaymentPlans\Domain\Notification\ScheduleEmailService;
use FChubPaymentPlans\Domain\Schedule\DepositScheduleCreator;
use FChubPaymentPlans\Domain\Schedule\DueScheduleProcessor;
use FChubPaymentPlans\Domain\Schedule\RetryPlanner;
use FChubPaymentPlans\Domain\Schedule\ScheduleDiagnostics;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobRestorer;
use FChubPaymentPlans\Domain\Schedule\ScheduleJobScheduler;
use FChubPaymentPlans\Domain\Schedule\ScheduleLockManager;
use FChubPaymentPlans\Domain\Schedule\ScheduleRecoveryService;
use FChubPaymentPlans\Domain\Schedule\ScheduleReminderService;
use FChubPaymentPlans\Domain\Schedule\ScheduleStatePolicy;
use FChubPaymentPlans\FluentCart\CheckoutProjectionHooks;
use FChubPaymentPlans\FluentCart\CheckoutRuntimeContext;
use FChubPaymentPlans\FluentCart\CheckoutLineItemDisplayHooks;
use FChubPaymentPlans\FluentCart\CustomerDashboardHooks;
use FChubPaymentPlans\FluentCart\CustomerMergeHooks;
use FChubPaymentPlans\FluentCart\CustomerPortalEndpoint;
use FChubPaymentPlans\FluentCart\CustomerPortalRenderer;
use FChubPaymentPlans\FluentCart\DashboardStatsHooks;
use FChubPaymentPlans\FluentCart\DepositScheduleHooks;
use FChubPaymentPlans\FluentCart\BalanceOrderStock;
use FChubPaymentPlans\FluentCart\BalanceSettlementCompatibilityHooks;
use FChubPaymentPlans\FluentCart\GuestBalanceReceiptHooks;
use FChubPaymentPlans\FluentCart\NativeBalancePaymentHooks;
use FChubPaymentPlans\FluentCart\NativeRenewalHooks;
use FChubPaymentPlans\FluentCart\OrderActivityLogger;
use FChubPaymentPlans\FluentCart\OrderEmailEntitlementsHooks;
use FChubPaymentPlans\FluentCart\OrderSnapshotRecovery;
use FChubPaymentPlans\FluentCart\OrderWidgetRenderer;
use FChubPaymentPlans\FluentCart\OrderWidgets;
use FChubPaymentPlans\FluentCart\ProductPageHooks;
use FChubPaymentPlans\FluentCart\ProductPagePanelRenderer;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\FluentCart\ProductPageSelection;
use FChubPaymentPlans\FluentCart\SchedulePresentationResolver;
use FChubPaymentPlans\FluentCart\ScheduleRuntimeHooks;
use FChubPaymentPlans\FluentCart\ShopCardBadgeHooks;
use FChubPaymentPlans\Http\Controllers\DiagnosticsController;
use FChubPaymentPlans\Http\Controllers\ProductPagePreviewController;
use FChubPaymentPlans\Http\Controllers\ProductPlanController;
use FChubPaymentPlans\Http\Controllers\ScheduleController;
use FChubPaymentPlans\Http\Controllers\ShopCardChoiceController;
use FChubPaymentPlans\Http\Controllers\SettingsController;
use FChubPaymentPlans\Http\RestRouteRegistrar;
use FChubPaymentPlans\Settings\PluginSettingsRepository;
use FChubPaymentPlans\Storage\AttemptRepository;
use FChubPaymentPlans\Storage\EventRepository;
use FChubPaymentPlans\Storage\Migrations;
use FChubPaymentPlans\Storage\ProductCatalogReader;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Storage\ScheduleReportingQuery;
use FChubPaymentPlans\Storage\ScheduleRepository;
use FChubPaymentPlans\Support\AdminAssets;
use FChubPaymentPlans\Support\AdminFallbackRenderer;
use FChubPaymentPlans\Support\AdminMenu;
use FChubPaymentPlans\Support\AdminPageRenderer;
use FChubPaymentPlans\Support\Clock;
use FChubPaymentPlans\Support\FluentCartProductRouteAssets;
use FChubPaymentPlans\Support\MoneyFormatter;

final class Services
{
    public static function register(ServiceContainer $container): void
    {
        $container->set(Clock::class, static fn (): Clock => new Clock());
        $container->set(Migrations::class, static function () use ($container): Migrations {
            return new Migrations(self::wpdb(), $container->get(ScheduleJobRestorer::class));
        });
        $container->set(ProductCatalogReader::class, static fn (): ProductCatalogReader => new ProductCatalogReader());
        $container->set(ProductPlanConfigRepository::class, static fn (): ProductPlanConfigRepository => new ProductPlanConfigRepository(
            catalog: $container->get(ProductCatalogReader::class),
        ));
        $container->set(ScheduleRepository::class, static function (): ScheduleRepository {
            return new ScheduleRepository(self::wpdb());
        });
        $container->set(ScheduleReportingQuery::class, static function (): ScheduleReportingQuery {
            return new ScheduleReportingQuery(self::wpdb());
        });
        $container->set(AttemptRepository::class, static function (): AttemptRepository {
            return new AttemptRepository(self::wpdb());
        });
        $container->set(EventRepository::class, static function (): EventRepository {
            return new EventRepository(self::wpdb());
        });
        $container->set(DueDateResolver::class, static fn (): DueDateResolver => new DueDateResolver());
        $container->set(MerchantTextResolver::class, static fn (): MerchantTextResolver => new MerchantTextResolver());
        $container->set(PlanConfigValidator::class, static fn (): PlanConfigValidator => new PlanConfigValidator());
        $container->set(PluginSettingsRepository::class, static fn (): PluginSettingsRepository => new PluginSettingsRepository());
        $container->set(MoneyFormatter::class, static fn (): MoneyFormatter => new MoneyFormatter());
        $container->set(BalanceOrderSchedulePolicy::class, static fn (): BalanceOrderSchedulePolicy => new BalanceOrderSchedulePolicy());
        $container->set(BalanceOrderLinkService::class, static fn (): BalanceOrderLinkService => new BalanceOrderLinkService(
            $container->get(ScheduleRepository::class),
            $container->get(BalanceOrderSchedulePolicy::class),
        ));
        $container->set(ProductPlanResolver::class, static fn (): ProductPlanResolver => new ProductPlanResolver(
            $container->get(ProductPlanConfigRepository::class),
        ));
        $container->set(CartPlanDetector::class, static fn (): CartPlanDetector => new CartPlanDetector(
            $container->get(ProductPlanResolver::class),
        ));
        $container->set(QuoteCalculator::class, static fn (): QuoteCalculator => new QuoteCalculator(
            $container->get(DueDateResolver::class),
            $container->get(MerchantTextResolver::class),
        ));
        $container->set(GatewayCapabilityResolver::class, static fn (): GatewayCapabilityResolver => new GatewayCapabilityResolver());
        $container->set(GatewayCapabilityMatrix::class, static fn (): GatewayCapabilityMatrix => new GatewayCapabilityMatrix(
            $container->get(GatewayCapabilityResolver::class),
            $container->get(ScheduleRepository::class),
        ));
        $container->set(CartProjection::class, static fn (): CartProjection => new CartProjection());
        $container->set(DepositScheduleCreator::class, static fn (): DepositScheduleCreator => new DepositScheduleCreator());
        $container->set(ScheduleStatePolicy::class, static fn (): ScheduleStatePolicy => new ScheduleStatePolicy());
        $container->set(ScheduleJobScheduler::class, static fn (): ScheduleJobScheduler => new ScheduleJobScheduler());
        $container->set(RetryPlanner::class, static fn (): RetryPlanner => new RetryPlanner());
        $container->set(ScheduleEmailService::class, static fn (): ScheduleEmailService => new ScheduleEmailService(
            $container->get(BalanceOrderLinkService::class),
            $container->get(BalanceOrderSchedulePolicy::class),
            $container->get(Clock::class),
            $container->get(MoneyFormatter::class),
        ));
        $container->set(ScheduleLockManager::class, static fn (): ScheduleLockManager => new ScheduleLockManager(
            $container->get(ScheduleRepository::class),
        ));
        $container->set(NativeBalanceOrderFactory::class, static fn (): NativeBalanceOrderFactory => new NativeBalanceOrderFactory(
            $container->get(ScheduleRepository::class),
            $container->get(AttemptRepository::class),
            $container->get(EventRepository::class),
            links: $container->get(BalanceOrderLinkService::class),
            policy: $container->get(BalanceOrderSchedulePolicy::class),
            locks: $container->get(ScheduleLockManager::class),
        ));
        $container->set(NativeBalancePaymentLinkGuard::class, static fn (): NativeBalancePaymentLinkGuard => new NativeBalancePaymentLinkGuard(
            $container->get(ScheduleRepository::class),
            policy: $container->get(BalanceOrderSchedulePolicy::class),
        ));
        $container->set(OrderActivityLogger::class, static fn (): OrderActivityLogger => new OrderActivityLogger());
        $container->set(BalanceCompletionService::class, static fn (): BalanceCompletionService => new BalanceCompletionService(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            activityLogger: $container->get(OrderActivityLogger::class),
            emails: $container->get(ScheduleEmailService::class),
            locks: $container->get(ScheduleLockManager::class),
        ));
        $container->set(DueScheduleProcessor::class, static fn (): DueScheduleProcessor => new DueScheduleProcessor(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            $container->get(ScheduleLockManager::class),
            $container->get(NativeBalanceOrderFactory::class),
            $container->get(ScheduleEmailService::class),
            $container->get(BalanceOrderSchedulePolicy::class),
        ));
        $container->set(ScheduleJobRestorer::class, static fn (): ScheduleJobRestorer => new ScheduleJobRestorer(
            $container->get(ScheduleRepository::class),
            $container->get(ScheduleLockManager::class),
            $container->get(ScheduleJobScheduler::class),
            $container->get(DueScheduleProcessor::class),
        ));
        $container->set(ScheduleReminderService::class, static fn (): ScheduleReminderService => new ScheduleReminderService(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            $container->get(ScheduleEmailService::class),
            $container->get(BalanceOrderSchedulePolicy::class),
            $container->get(Clock::class),
            $container->get(ScheduleLockManager::class),
        ));
        $container->set(NativeRenewalTracker::class, static fn (): NativeRenewalTracker => new NativeRenewalTracker(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            $container->get(RetryPlanner::class),
            jobScheduler: $container->get(ScheduleJobScheduler::class),
            activityLogger: $container->get(OrderActivityLogger::class),
            emails: $container->get(ScheduleEmailService::class),
            locks: $container->get(ScheduleLockManager::class),
        ));
        $container->set(ScheduleRecoveryService::class, static fn (): ScheduleRecoveryService => new ScheduleRecoveryService(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            $container->get(RetryPlanner::class),
            $container->get(NativeBalanceOrderFactory::class),
            $container->get(BalanceOrderLinkService::class),
            $container->get(BalanceOrderSchedulePolicy::class),
            $container->get(ScheduleJobScheduler::class),
            $container->get(BalanceCompletionService::class),
            $container->get(OrderActivityLogger::class),
            $container->get(ScheduleEmailService::class),
            $container->get(ScheduleLockManager::class),
        ));
        $container->set(ScheduleDiagnostics::class, static fn (): ScheduleDiagnostics => new ScheduleDiagnostics(
            $container->get(EventRepository::class),
        ));
        $container->set(CheckoutRuntimeContext::class, static fn (): CheckoutRuntimeContext => new CheckoutRuntimeContext());
        $container->set(CheckoutProjectionHooks::class, static fn (): CheckoutProjectionHooks => new CheckoutProjectionHooks(
            $container->get(CartPlanDetector::class),
            $container->get(QuoteCalculator::class),
            $container->get(GatewayCapabilityResolver::class),
            $container->get(CartProjection::class),
            $container->get(Clock::class),
            $container->get(CheckoutRuntimeContext::class),
        ));
        $container->set(CheckoutLineItemDisplayHooks::class, static fn (): CheckoutLineItemDisplayHooks => new CheckoutLineItemDisplayHooks(
            $container->get(MoneyFormatter::class),
        ));
        $container->set(DepositScheduleHooks::class, static fn (): DepositScheduleHooks => new DepositScheduleHooks(
            $container->get(ScheduleRepository::class),
            $container->get(Clock::class),
            $container->get(EventRepository::class),
            $container->get(DepositScheduleCreator::class),
            $container->get(ScheduleStatePolicy::class),
            $container->get(ScheduleJobScheduler::class),
            balanceOrders: $container->get(NativeBalanceOrderFactory::class),
            balanceCompletion: $container->get(BalanceCompletionService::class),
            balancePolicy: $container->get(BalanceOrderSchedulePolicy::class),
            emails: $container->get(ScheduleEmailService::class),
            activityLogger: $container->get(OrderActivityLogger::class),
            locks: $container->get(ScheduleLockManager::class),
        ));
        $container->set(BalanceOrderStock::class, static fn (): BalanceOrderStock => new BalanceOrderStock());
        $container->set(NativeBalancePaymentHooks::class, static fn (): NativeBalancePaymentHooks => new NativeBalancePaymentHooks(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            $container->get(Clock::class),
            $container->get(NativeBalanceOrderFactory::class),
            $container->get(NativeBalancePaymentLinkGuard::class),
            $container->get(BalanceCompletionService::class),
        ));
        $container->set(ScheduleRuntimeHooks::class, static fn (): ScheduleRuntimeHooks => new ScheduleRuntimeHooks(
            $container->get(ScheduleRepository::class),
            $container->get(EventRepository::class),
            $container->get(Clock::class),
            $container->get(DueScheduleProcessor::class),
            $container->get(ScheduleReminderService::class),
            $container->get(ScheduleLockManager::class),
            jobScheduler: $container->get(ScheduleJobScheduler::class),
        ));
        $container->set(NativeRenewalHooks::class, static fn (): NativeRenewalHooks => new NativeRenewalHooks(
            $container->get(NativeRenewalTracker::class),
            $container->get(Clock::class),
        ));
        $container->set(
            BalanceSettlementCompatibilityHooks::class,
            static fn (): BalanceSettlementCompatibilityHooks => new BalanceSettlementCompatibilityHooks(),
        );
        $container->set(OrderSnapshotRecovery::class, static fn (): OrderSnapshotRecovery => new OrderSnapshotRecovery(
            productPlans: $container->get(ProductPlanConfigRepository::class),
            dueDateResolver: $container->get(DueDateResolver::class),
            clock: $container->get(Clock::class),
        ));
        $container->set(SchedulePresentationResolver::class, static fn (): SchedulePresentationResolver => new SchedulePresentationResolver(
            $container->get(ScheduleRepository::class),
            productPlans: $container->get(ProductPlanConfigRepository::class),
            dueDateResolver: $container->get(DueDateResolver::class),
            clock: $container->get(Clock::class),
            balancePolicy: $container->get(BalanceOrderSchedulePolicy::class),
            snapshotRecovery: $container->get(OrderSnapshotRecovery::class),
        ));
        $container->set(OrderWidgetRenderer::class, static fn (): OrderWidgetRenderer => new OrderWidgetRenderer());
        $container->set(CustomerPortalRenderer::class, static fn (): CustomerPortalRenderer => new CustomerPortalRenderer());
        $container->set(CustomerPortalEndpoint::class, static fn (): CustomerPortalEndpoint => new CustomerPortalEndpoint(
            $container->get(ScheduleRepository::class),
            clock: $container->get(Clock::class),
            balancePolicy: $container->get(BalanceOrderSchedulePolicy::class),
            resolver: $container->get(SchedulePresentationResolver::class),
            renderer: $container->get(CustomerPortalRenderer::class),
        ));
        $container->set(OrderWidgets::class, static fn (): OrderWidgets => new OrderWidgets(
            $container->get(ScheduleRepository::class),
            productPlans: $container->get(ProductPlanConfigRepository::class),
            dueDateResolver: $container->get(DueDateResolver::class),
            clock: $container->get(Clock::class),
            balancePolicy: $container->get(BalanceOrderSchedulePolicy::class),
            resolver: $container->get(SchedulePresentationResolver::class),
            renderer: $container->get(OrderWidgetRenderer::class),
        ));
        $container->set(CustomerDashboardHooks::class, static fn (): CustomerDashboardHooks => new CustomerDashboardHooks(
            $container->get(ScheduleRepository::class),
            balancePolicy: $container->get(BalanceOrderSchedulePolicy::class),
            clock: $container->get(Clock::class),
        ));
        $container->set(OrderEmailEntitlementsHooks::class, static fn (): OrderEmailEntitlementsHooks => new OrderEmailEntitlementsHooks(
            $container->get(ScheduleRepository::class),
            balancePolicy: $container->get(BalanceOrderSchedulePolicy::class),
            links: $container->get(BalanceOrderLinkService::class),
            clock: $container->get(Clock::class),
        ));
        $container->set(DashboardStatsHooks::class, static fn (): DashboardStatsHooks => new DashboardStatsHooks(
            $container->get(ScheduleRepository::class),
            $container->get(ScheduleReportingQuery::class),
        ));
        $container->set(ShopCardBadgeHooks::class, static fn (): ShopCardBadgeHooks => new ShopCardBadgeHooks(
            $container->get(ProductPlanConfigRepository::class),
            $container->get(DueDateResolver::class),
            $container->get(Clock::class),
            $container->get(MoneyFormatter::class),
        ));
        $container->set(CustomerMergeHooks::class, static fn (): CustomerMergeHooks => new CustomerMergeHooks(
            self::wpdb(),
            $container->get(ScheduleRepository::class),
        ));
        $container->set(GuestBalanceReceiptHooks::class, static fn (): GuestBalanceReceiptHooks => new GuestBalanceReceiptHooks(
            $container->get(ScheduleRepository::class),
            $container->get(BalanceOrderLinkService::class),
            $container->get(Clock::class),
        ));
        $container->set(ProductPageSelection::class, static fn (): ProductPageSelection => new ProductPageSelection());
        $container->set(ProductPagePreviewBuilder::class, static fn (): ProductPagePreviewBuilder => new ProductPagePreviewBuilder(
            $container->get(ProductPlanConfigRepository::class),
            $container->get(ProductPlanResolver::class),
            $container->get(QuoteCalculator::class),
            $container->get(MerchantTextResolver::class),
            $container->get(Clock::class),
            $container->get(MoneyFormatter::class),
            $container->get(PluginSettingsRepository::class),
            $container->get(ProductPageSelection::class),
        ));
        $container->set(ProductPagePanelRenderer::class, static fn (): ProductPagePanelRenderer => new ProductPagePanelRenderer());
        $container->set(ProductPageHooks::class, static fn (): ProductPageHooks => new ProductPageHooks(
            $container->get(ProductPagePreviewBuilder::class),
            $container->get(ProductPagePanelRenderer::class),
            $container->get(ProductPageSelection::class),
        ));
        $container->set(StatusLabelProvider::class, static fn (): StatusLabelProvider => new StatusLabelProvider());
        $container->set(CollectionModeLabelProvider::class, static fn (): CollectionModeLabelProvider => new CollectionModeLabelProvider());
        $container->set(AttemptStatusLabelProvider::class, static fn (): AttemptStatusLabelProvider => new AttemptStatusLabelProvider());
        $container->set(GatewayCapabilityLabelProvider::class, static fn (): GatewayCapabilityLabelProvider => new GatewayCapabilityLabelProvider());
        $container->set(ProductPlanController::class, static fn (): ProductPlanController => new ProductPlanController(
            $container->get(ProductPlanConfigRepository::class),
            $container->get(PlanConfigValidator::class),
        ));
        $container->set(ScheduleController::class, static fn (): ScheduleController => new ScheduleController(
            $container->get(ScheduleRepository::class),
            $container->get(ScheduleRecoveryService::class),
            reporting: $container->get(ScheduleReportingQuery::class),
        ));
        $container->set(SettingsController::class, static fn (): SettingsController => new SettingsController(
            $container->get(PluginSettingsRepository::class),
        ));
        $container->set(ProductPagePreviewController::class, static fn (): ProductPagePreviewController => new ProductPagePreviewController(
            $container->get(ProductPagePreviewBuilder::class),
            $container->get(ProductPagePanelRenderer::class),
        ));
        $container->set(ShopCardChoiceController::class, static fn (): ShopCardChoiceController => new ShopCardChoiceController(
            $container->get(ProductPagePreviewBuilder::class),
        ));
        $container->set(DiagnosticsController::class, static fn (): DiagnosticsController => new DiagnosticsController(
            $container->get(ScheduleRepository::class),
            $container->get(ScheduleDiagnostics::class),
            $container->get(GatewayCapabilityMatrix::class),
        ));
        $container->set(RestRouteRegistrar::class, static fn (): RestRouteRegistrar => new RestRouteRegistrar(
            $container->get(ProductPlanController::class),
            $container->get(ScheduleController::class),
            $container->get(DiagnosticsController::class),
            $container->get(SettingsController::class),
            $container->get(ProductPagePreviewController::class),
            $container->get(ShopCardChoiceController::class),
        ));
        $container->set(AdminAssets::class, static fn (): AdminAssets => new AdminAssets());
        $container->set(FluentCartProductRouteAssets::class, static fn (): FluentCartProductRouteAssets => new FluentCartProductRouteAssets(
            $container->get(AdminAssets::class),
        ));
        $container->set(AdminFallbackRenderer::class, static fn (): AdminFallbackRenderer => new AdminFallbackRenderer());
        $container->set(AdminPageRenderer::class, static fn (): AdminPageRenderer => new AdminPageRenderer(
            $container->get(AdminAssets::class),
            $container->get(AdminFallbackRenderer::class),
        ));
        $container->set(AdminMenu::class, static fn (): AdminMenu => new AdminMenu());
    }

    private static function wpdb(): \wpdb
    {
        global $wpdb;

        if (! $wpdb instanceof \wpdb) {
            throw new \RuntimeException('WordPress database connection is not available.');
        }

        return $wpdb;
    }
}
