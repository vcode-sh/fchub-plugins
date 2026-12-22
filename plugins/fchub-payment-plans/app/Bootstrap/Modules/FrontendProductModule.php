<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Bootstrap\Modules;

use FChubPaymentPlans\Bootstrap\LazyHooks;
use FChubPaymentPlans\Bootstrap\ModuleContract;
use FChubPaymentPlans\Bootstrap\ServiceContainer;
use FChubPaymentPlans\FluentCart\ProductPageHooks;
use FChubPaymentPlans\FluentCart\ProductPagePreviewBuilder;
use FChubPaymentPlans\FluentCart\ShopCardBadgeHooks;
use FChubPaymentPlans\Storage\ProductPlanConfigRepository;
use FChubPaymentPlans\Support\Constants;

final class FrontendProductModule implements ModuleContract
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

        $registerFrontendAssets = static function (): void {
            if (! function_exists('wp_style_is') || ! wp_style_is('fchub-payment-plans-product-page', 'registered')) {
                wp_register_style(
                    'fchub-payment-plans-product-page',
                    FCHUB_PAYMENT_PLANS_URL . 'assets/frontend/product-page.css',
                    [],
                    FCHUB_PAYMENT_PLANS_VERSION,
                );
            }

            if (! function_exists('wp_script_is') || ! wp_script_is('fchub-payment-plans-product-page', 'registered')) {
                wp_register_script(
                    'fchub-payment-plans-product-page',
                    FCHUB_PAYMENT_PLANS_URL . 'assets/frontend/product-page.js',
                    [],
                    FCHUB_PAYMENT_PLANS_VERSION,
                    true,
                );
            }
        };

        $assetsEnqueued = false;
        $enqueueFrontendAssets = static function () use ($container, $registerFrontendAssets, &$assetsEnqueued): void {
            if ($assetsEnqueued || is_admin()) {
                return;
            }

            $enabledProductIds = $container->has(ProductPlanConfigRepository::class)
                ? $container->get(ProductPlanConfigRepository::class)->enabledProductIds()
                : [];

            if ($enabledProductIds === []) {
                return;
            }

            $registerFrontendAssets();
            $assetsEnqueued = true;

            wp_enqueue_style('fchub-payment-plans-product-page');
            wp_enqueue_script('fchub-payment-plans-product-page');

            $shopCardChoices = $container->has(ProductPagePreviewBuilder::class)
                ? $container->get(ProductPagePreviewBuilder::class)->shopCardChoiceMap()
                : [];

            $config = wp_json_encode(
                [
                    'previewRestBase' => rest_url(Constants::REST_NAMESPACE . '/product-preview/'),
                    'shopCardChoices' => $shopCardChoices,
                    'enabledProductIds' => $enabledProductIds,
                    'viewOptionsText' => __('View Options', Constants::TEXT_DOMAIN),
                ],
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
            );

            if (is_string($config)) {
                wp_add_inline_script(
                    'fchub-payment-plans-product-page',
                    'window.fchubPaymentPlansFrontend = ' . $config . ';',
                    'before',
                );
            }
        };

        LazyHooks::action($container, 'fluent_cart/product/single/before_actions_block', ProductPageHooks::class, 'renderBeforeActionsBlock', 15, 1);
        LazyHooks::filter($container, 'render_block_fluent-cart/buy-section', ProductPageHooks::class, 'appendPanelToBuySection', 20, 2);
        LazyHooks::filter($container, 'fluent_cart/cart/item_modify', ProductPageHooks::class, 'decorateVariationForPurchaseMode', 20, 2);

        add_action('fluent_cart/product/single/before_actions_block', static function () use ($enqueueFrontendAssets): void {
            $enqueueFrontendAssets();
        }, 14, 0);
        add_filter('render_block_fluent-cart/buy-section', static function (string $content) use ($enqueueFrontendAssets): string {
            $enqueueFrontendAssets();

            return $content;
        }, 19, 1);

        if ($container->has(ShopCardBadgeHooks::class)) {
            LazyHooks::filter($container, 'fluent_cart/product/card_classes', ShopCardBadgeHooks::class, 'addCardClasses', 20, 2);
            LazyHooks::action($container, 'fluent_cart/product/group/after_price_block', ShopCardBadgeHooks::class, 'renderBadge', 20, 1);

            add_filter('fluent_cart/product/card_classes', static function (array $classes) use ($enqueueFrontendAssets): array {
                $enqueueFrontendAssets();

                return $classes;
            }, 19, 1);
            add_action('fluent_cart/product/group/after_price_block', static function () use ($enqueueFrontendAssets): void {
                $enqueueFrontendAssets();
            }, 19, 0);
        }

        $invalidateCache = static function () use ($container): void {
            if ($container->has(ProductPlanConfigRepository::class)) {
                $container->get(ProductPlanConfigRepository::class)->flushCache();
            }

            ProductPlanConfigRepository::invalidateTransients();
        };
        $invalidateForProductPost = static function (mixed $postId = null) use ($invalidateCache): void {
            if (
                is_numeric($postId)
                && (int) $postId > 0
                && function_exists('get_post_type')
            ) {
                $postType = get_post_type((int) $postId);
                if (is_string($postType) && $postType !== '' && $postType !== 'fluent-products') {
                    return;
                }
            }

            $invalidateCache();
        };
        add_action('save_post_fluent-products', $invalidateCache);
        add_action('trashed_post', $invalidateForProductPost, 10, 1);
        add_action('before_delete_post', $invalidateForProductPost, 10, 1);
        add_action('fluent_cart/product_updated', $invalidateCache);
        add_action('fluent_cart/product_deleted', $invalidateCache);
        add_action('fluent_cart/variation_updated', $invalidateCache);
        add_action('fluent_cart/variation_deleted', $invalidateCache);

        add_action('wp_enqueue_scripts', static function () use ($registerFrontendAssets, $enqueueFrontendAssets): void {
            if (is_admin()) {
                return;
            }

            $registerFrontendAssets();

            if (! self::isStorefrontContext()) {
                return;
            }

            $enqueueFrontendAssets();
        });
    }

    private static function isStorefrontContext(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['fluent-cart'])) {
            return true;
        }

        if (
            (function_exists('is_singular') && is_singular('fluent-products'))
            || (function_exists('is_post_type_archive') && is_post_type_archive('fluent-products'))
            || (function_exists('is_tax') && is_tax(['product-categories', 'product-brands']))
        ) {
            return true;
        }

        $templateService = '\\FluentCart\\App\\Services\\TemplateService';
        if (class_exists($templateService) && is_callable([$templateService, 'getCurrentFcPageType'])) {
            $pageType = $templateService::getCurrentFcPageType();
            if (is_string($pageType) && trim($pageType) !== '') {
                return true;
            }
        }

        if (function_exists('get_post')) {
            $post = get_post();
            if (is_object($post) && isset($post->post_content) && is_string($post->post_content)) {
                if (str_contains($post->post_content, 'fluent-cart/') || str_contains($post->post_content, '[fluent_cart')) {
                    return true;
                }
            }
        }

        return false;
    }
}
