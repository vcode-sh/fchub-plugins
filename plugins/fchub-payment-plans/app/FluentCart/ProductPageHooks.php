<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Json;

final readonly class ProductPageHooks
{
    public function __construct(
        private ProductPagePreviewBuilder $previewBuilder,
        private ProductPagePanelRenderer $renderer,
        private ProductPageSelection $selection,
    ) {
    }

    public function register(): void
    {
        add_action('fluent_cart/product/single/before_actions_block', [$this, 'renderBeforeActionsBlock'], 15, 1);
        add_filter('render_block_fluent-cart/buy-section', [$this, 'appendPanelToBuySection'], 20, 2);
        add_filter('fluent_cart/cart/item_modify', [$this, 'decorateVariationForPurchaseMode'], 20, 2);
    }

    /**
     * Native FluentCart hook fired inside ProductRenderer::renderPurchaseButtons()
     * for single product pages, Quick View modals, standalone Buy Sections,
     * shortcodes, and page-builder elements.
     *
     * @param array<string, mixed> $context
     */
    public function renderBeforeActionsBlock(array $context): void
    {
        if (is_admin() && (! function_exists('wp_doing_ajax') || ! wp_doing_ajax())) {
            return;
        }

        $product = $context['product'] ?? null;
        $productId = $this->extractProductId($product);
        if ($productId <= 0) {
            return;
        }

        $variant = $context['variant'] ?? null;
        $variationId = $this->extractVariationId($variant);

        $panel = $this->renderPanelForProduct($productId, $variationId);
        if ($panel !== '') {
            echo $panel; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside ProductPagePanelRenderer.
        }
    }

    /**
     * Fallback for custom inner-block Buy Section layouts that do not call
     * ProductRenderer::renderPurchaseButtons(). Skips when the native action
     * already rendered the selector.
     *
     * @param array<string, mixed> $block
     */
    public function appendPanelToBuySection(string $content, array $block): string
    {
        unset($block);

        if (is_admin() || str_contains($content, 'data-fchub-payment-plan-product-card')) {
            return $content;
        }

        $productId = $this->productIdFromContent($content);
        if ($productId <= 0) {
            return $content;
        }

        $variationId = $this->variationIdFromContent($content);
        $panel = $this->renderPanelForProduct($productId, $variationId);

        if ($panel === '') {
            return $content;
        }

        return preg_replace(
            '/(<div[^>]*class="[^"]*fct-product-buttons-wrap[^"]*"[^>]*>)/',
            $panel . '$1',
            $content,
            1,
        ) ?: ($panel . $content);
    }

    /**
     * Attach the shopper's selected purchase mode (payment_plan vs full_payment)
     * without disturbing the variation's existing FluentCart other_info attributes.
     *
     * @param array<string, mixed> $context
     */
    public function decorateVariationForPurchaseMode(mixed $variation, array $context): mixed
    {
        if (! is_object($variation)) {
            return $variation;
        }

        $variationId = max(
            (int) ($context['item_id'] ?? 0),
            $this->extractVariationId($variation),
        );
        $productId = $this->extractVariationProductId($variation);

        if ($variationId <= 0) {
            return $variation;
        }

        $mode = $this->selection->currentMode($variationId, $productId);
        if ($mode === '') {
            return $variation;
        }

        $otherInfo = $this->readOtherInfo($variation);
        $otherInfo['fchub_payment_plan_purchase_mode'] = $mode;

        if (method_exists($variation, 'setAttribute')) {
            $variation->setAttribute('other_info', $otherInfo);

            return $variation;
        }

        if ($variation instanceof \stdClass || property_exists($variation, 'other_info')) {
            $variation->other_info = $otherInfo;
        }

        return $variation;
    }

    private function renderPanelForProduct(int $productId, int $variationId): string
    {
        $selectedParam = isset($_GET['selected']) && is_scalar($_GET['selected']) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            ? absint(wp_unslash((string) $_GET['selected'])) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            : 0;
        $initialVariationId = $selectedParam > 0 ? $selectedParam : $variationId;

        $preview = $this->previewBuilder->buildForProduct($productId, $initialVariationId);

        return $this->renderer->render(
            $preview,
            rest_url(Constants::REST_NAMESPACE . '/product-preview/' . $productId),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function readOtherInfo(object $variation): array
    {
        $raw = null;

        if (method_exists($variation, 'getAttribute')) {
            $raw = $variation->getAttribute('other_info');
        } elseif (isset($variation->other_info)) {
            $raw = $variation->other_info;
        } else {
            $vars = get_object_vars($variation);
            $raw = $vars['other_info'] ?? null;
        }

        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && trim($raw) !== '') {
            return Json::decodeArray($raw);
        }

        return [];
    }

    private function extractProductId(mixed $product): int
    {
        if (is_object($product)) {
            if (isset($product->ID) && is_numeric($product->ID)) {
                return (int) $product->ID;
            }
            if (isset($product->id) && is_numeric($product->id)) {
                return (int) $product->id;
            }
        }

        return 0;
    }

    private function extractVariationId(mixed $variant): int
    {
        if (is_object($variant)) {
            if (method_exists($variant, 'getAttribute')) {
                $id = $variant->getAttribute('id');
                if (is_numeric($id)) {
                    return (int) $id;
                }
            }
            if (isset($variant->id) && is_numeric($variant->id)) {
                return (int) $variant->id;
            }
        }

        return 0;
    }

    private function extractVariationProductId(object $variation): int
    {
        if (method_exists($variation, 'getAttribute')) {
            $postId = $variation->getAttribute('post_id');
            if (is_numeric($postId)) {
                return (int) $postId;
            }
        }

        if (isset($variation->post_id) && is_numeric($variation->post_id)) {
            return (int) $variation->post_id;
        }

        return 0;
    }

    private function productIdFromContent(string $content): int
    {
        if (preg_match('/data-product-id="(\d+)"/', $content, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function variationIdFromContent(string $content): int
    {
        if (preg_match('/data-fluent-cart-(?:direct-checkout|add-to-cart)-button[^>]*data-cart-id="(\d+)"/', $content, $matches) === 1) {
            return (int) $matches[1];
        }

        if (preg_match('/data-cart-id="(\d+)"/', $content, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }
}
