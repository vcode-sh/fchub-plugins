<?php

declare(strict_types=1);

namespace FChubRedsys\Bootstrap\Modules;

use FChubRedsys\Bootstrap\ContainerAwareModule;
use FChubRedsys\Bootstrap\ContainerContract;
use FChubRedsys\Bootstrap\Services;
use FChubRedsys\Gateway\RedsysBrowserReturnController;
use FChubRedsys\Gateway\RedsysCheckoutNoticeHooks;
use FChubRedsys\Gateway\RedsysGatewayRegistrar;
use FChubRedsys\Gateway\RedsysHandoffController;
use FChubRedsys\Gateway\RedsysOrderDetailsHooks;
use FChubRedsys\Gateway\RedsysReceiptRedirectController;
use FChubRedsys\Subscription\RedsysMitRenewalService;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalProcessor;
use FChubRedsys\Subscription\RedsysSubscriptionRenewalScheduler;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\RedsysOptionMaintenance;

defined('ABSPATH') || exit;

final class FluentCartRuntimeModule implements ContainerAwareModule
{
    public function __construct(private readonly ContainerContract $container)
    {
    }

    public function register(): void
    {
        if (!defined('FLUENTCART_VERSION')) {
            return;
        }

        /** @var RedsysGatewayRegistrar $registrar */
        $registrar = $this->container->get(Services::GATEWAY_REGISTRAR);
        $orderDetailsHooks = new RedsysOrderDetailsHooks();
        $subscriptions = new \FChubRedsys\Gateway\RedsysSubscriptions();

        add_filter('fluent_cart/ipn_url_' . Constants::GATEWAY_SLUG, static function (mixed $data = []): array {
            $result = is_array($data) ? $data : [];

            if (isset($result['listener_url']) && is_string($result['listener_url']) && trim($result['listener_url']) !== '') {
                return $result;
            }

            $path = '/?fluent-cart=fct_payment_listener_ipn&method=' . Constants::GATEWAY_SLUG;
            $result['listener_url'] = function_exists('home_url') ? home_url($path) : site_url($path);

            return $result;
        });
        add_filter('fchub_redsys/mit_renewal_service', static function ($service): RedsysMitRenewalService {
            return $service instanceof RedsysMitRenewalService ? $service : new RedsysMitRenewalService();
        });
        add_filter(
            'fchub_redsys/subscription_renewal_processor',
            static function ($processor): RedsysSubscriptionRenewalProcessor {
                return $processor instanceof RedsysSubscriptionRenewalProcessor
                    ? $processor
                    : new RedsysSubscriptionRenewalProcessor();
            }
        );
        add_filter('fluent_cart/order/view', [$orderDetailsHooks, 'extendAdminOrder']);
        add_filter('fluent_cart/widgets/single_order', [$orderDetailsHooks, 'extendAdminWidgets'], 10, 2);
        add_filter('fluent_cart/widgets/single_order_page', [$orderDetailsHooks, 'extendAdminWidgets'], 10, 2);
        add_filter('fluent_cart/customer/order_data', [$orderDetailsHooks, 'extendCustomerOrder'], 10, 2);
        add_filter('fluent_cart/customer/order_details_section_parts', [$orderDetailsHooks, 'extendCustomerSections'], 10, 2);
        add_filter('fluent_cart/checkout_page_notices', [new RedsysCheckoutNoticeHooks(), 'appendFailureNotice'], 10, 2);

        add_action('action_scheduler_ensure_recurring_actions', [$subscriptions, 'ensureRecurringSchedulerBridge']);
        add_action('fluent_cart/scheduler/hourly_tasks', [$subscriptions, 'handleScheduledRenewalSync'], 20);
        add_action('fluent_cart/scheduler/daily_tasks', static function (): void {
            (new RedsysOptionMaintenance())->pruneExpiredOptions();
        }, 20);
        add_action(RedsysSubscriptionRenewalScheduler::ACTION_HOOK, [$subscriptions, 'handleScheduledRenewal'], 10, 3);
        add_action('fluent_cart/subscription_activated', [$subscriptions, 'handleSubscriptionActivated'], 10, 1);
        add_action('fluent_cart/subscription_renewed', [$subscriptions, 'handleSubscriptionRenewed'], 10, 1);
        add_action('fluent_cart/subscription_resumed', [$subscriptions, 'handleSubscriptionActivated'], 10, 1);
        add_action('fluent_cart/subscription_reactivated', [$subscriptions, 'handleSubscriptionActivated'], 10, 1);
        add_action('fluent_cart/subscription_paused', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/subscription_canceled', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/subscription_eot', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/subscription_expired_validity', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/payments/subscription_canceled', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/payments/subscription_expired', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/payments/subscription_completed', [$subscriptions, 'handleSubscriptionEnded'], 10, 1);
        add_action('fluent_cart/register_payment_methods', [$registrar, 'register']);
        add_action('template_redirect', static function (): void {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- fast-path guard before booting Redsys controllers.
            if (isset($_GET[Constants::QUERY_ACTION])) {
                (new RedsysHandoffController())->maybeRender();
                (new RedsysBrowserReturnController())->maybeRedirect();
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- fast-path guard before booting Redsys receipt redirect controller.
            if (isset($_GET['method'], $_GET['trx_hash']) && $_GET['method'] === Constants::GATEWAY_SLUG) {
                (new RedsysReceiptRedirectController())->maybeRedirect();
            }
        });
    }
}
