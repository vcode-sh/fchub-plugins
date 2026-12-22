<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class AdminMenu
{
    private const MENU_KEY = 'fchub_payment_plans';
    private const MODULE_IMPORT_MAP_CLASS = '\\FluentCart\\App\\Hooks\\Handlers\\ModuleImportMap';
    private const PRODUCT_MENU_ICON =
        '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16" fill="none">'
        . '<rect x="2" y="3" width="12" height="10.5" rx="2" stroke="currentColor" stroke-width="1.3"/>'
        . '<path d="M5 1.75V4M11 1.75V4M2 6.5H14" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/>'
        . '<path d="M5 9.75H7.25M8.75 9.75H11" stroke="currentColor" stroke-width="1.4" stroke-linecap="round"/>'
        . '</svg>';

    public function __construct(private readonly ?bool $nativeSpaAvailable = null)
    {
    }

    /**
     * @param array<string, array<string, mixed>> $items
     * @param array<string, mixed>|object|null $context
     * @return array<string, array<string, mixed>>
     */
    public function addProductMenuItem(array $items, array|object|null $context = null): array
    {
        if (! $this->canManage()) {
            return $items;
        }

        $productId = $this->productId($context);
        if ($productId <= 0) {
            return $items;
        }

        $items[self::MENU_KEY] = [
            'label' => __('Payment Plan', Constants::TEXT_DOMAIN),
            'link' => $this->fluentCartProductUrl($context, $productId),
            'icon' => self::PRODUCT_MENU_ICON,
        ];

        return $items;
    }

    /**
     * @param array<string, array<string, mixed>> $items
     * @return array<string, array<string, mixed>>
     */
    public function addGlobalMenuItem(array $items, mixed $context = null): array
    {
        if (! $this->canManage()) {
            return $items;
        }

        $link = $this->supportsNativeSpa()
            ? rtrim($this->fluentCartBaseUrl($context), '/') . '/payment-plans'
            : sprintf('admin.php?page=%s', Constants::PLUGIN_SLUG);

        $items[self::MENU_KEY] = [
            'label' => __('Payment Plans', Constants::TEXT_DOMAIN),
            'link' => $link,
        ];

        return $items;
    }

    private function canManage(): bool
    {
        return current_user_can('manage_options');
    }

    private function supportsNativeSpa(): bool
    {
        return $this->nativeSpaAvailable ?? class_exists(self::MODULE_IMPORT_MAP_CLASS);
    }

    /**
     * @param array<string, mixed>|object|null $context
     */
    private function productId(array|object|null $context): int
    {
        if (is_array($context)) {
            return absint($context['product_id'] ?? 0);
        }

        if (is_object($context) && isset($context->product_id)) {
            return absint($context->product_id);
        }

        return 0;
    }

    /**
     * @param array<string, mixed>|object|null $context
     */
    private function fluentCartProductUrl(array|object|null $context, int $productId): string
    {
        return rtrim($this->fluentCartBaseUrl($context), '/') . '/products/' . $productId . '/payment-plan';
    }

    private function fluentCartBaseUrl(mixed $context): string
    {
        $baseUrl = '';
        if (is_array($context) && is_string($context['base_url'] ?? null)) {
            $baseUrl = $context['base_url'];
        } elseif (is_object($context) && isset($context->base_url) && is_string($context->base_url)) {
            $baseUrl = $context->base_url;
        }

        if ($baseUrl === '') {
            $baseUrl = admin_url('admin.php?page=fluent-cart#/');
        }

        return $baseUrl;
    }
}
