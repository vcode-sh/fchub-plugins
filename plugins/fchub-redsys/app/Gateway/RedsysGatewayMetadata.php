<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\Assets;
use FChubRedsys\Support\Constants;

final class RedsysGatewayMetadata
{
    /**
     * @return list<string>
     */
    public static function supportedFeatures(RedsysSettings $settings): array
    {
        $supportedFeatures = ['payment', 'webhook', 'custom_payment', 'multi_currency', 'manual_subscription'];

        if ($settings->get('enable_refunds') === 'yes') {
            $supportedFeatures[] = 'refund';
        }

        if ($settings->get('enable_recurring') === 'yes') {
            $supportedFeatures[] = 'subscriptions';
            $supportedFeatures[] = 'system_subscription';
        }

        return array_values(array_unique($supportedFeatures));
    }

    /**
     * @return array<string, mixed>
     */
    public static function meta(RedsysSettings $settings): array
    {
        return [
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Gateway labels intentionally use the shared plugin text-domain constant.
            'title' => __('Redsys', Constants::TEXT_DOMAIN),
            'route' => Constants::GATEWAY_SLUG,
            'slug' => Constants::GATEWAY_SLUG,
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Gateway labels intentionally use the shared plugin text-domain constant.
            'label' => __('Redsys', Constants::TEXT_DOMAIN),
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Gateway labels intentionally use the shared plugin text-domain constant.
            'admin_title' => __('Redsys', Constants::TEXT_DOMAIN),
            'description' => $settings->get('enable_recurring') === 'yes'
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Gateway descriptions intentionally use the shared plugin text-domain constant.
                ? esc_html__('Pay through Redsys hosted checkout with MIT subscription renewals.', Constants::TEXT_DOMAIN)
                // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralDomain -- Gateway descriptions intentionally use the shared plugin text-domain constant.
                : esc_html__('Pay through Redsys hosted checkout.', Constants::TEXT_DOMAIN),
            'logo' => Assets::url('assets/redsys.png'),
            'icon' => Assets::url('assets/redsys.png'),
            'brand_color' => '#d71920',
            'upcoming' => false,
            'status' => $settings->get('is_active') === 'yes',
            'supported_features' => self::supportedFeatures($settings),
        ];
    }
}
