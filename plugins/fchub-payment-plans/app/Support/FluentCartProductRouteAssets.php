<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class FluentCartProductRouteAssets
{
    private const SCRIPT_HANDLE = 'fchub-payment-plans-fluentcart-product-route';
    private const FLUENT_CART_HOOKS_HANDLE = 'fluent-cart_global_admin_hooks';
    private const ENTRY = 'src/fluentcart-product-route.ts';
    private const SPA_MANIFEST_RELATIVE_PATH = 'assets/admin/.vite/fc-spa-manifest.json';

    public function __construct(private readonly AdminAssets $adminAssets = new AdminAssets())
    {
    }

    public function enqueue(): ?string
    {
        $manifest = $this->manifest();
        $entry = $this->entry($manifest);
        if (! is_array($entry) || ! is_string($entry['file'] ?? null)) {
            return null;
        }

        $this->enqueueStyles($this->adminAssets->cssFilesForEntry($entry, $manifest));
        wp_enqueue_script(
            self::SCRIPT_HANDLE,
            FCHUB_PAYMENT_PLANS_URL . 'assets/admin/' . ltrim($entry['file'], '/'),
            [self::FLUENT_CART_HOOKS_HANDLE, 'wp-i18n'],
            FCHUB_PAYMENT_PLANS_VERSION,
            false,
        );
        wp_add_inline_script(self::SCRIPT_HANDLE, $this->bootScript(), 'before');
        wp_set_script_translations(self::SCRIPT_HANDLE, Constants::TEXT_DOMAIN, FCHUB_PAYMENT_PLANS_PATH . 'languages');
        AdminAssets::markHandleAsModule(self::SCRIPT_HANDLE);

        return self::SCRIPT_HANDLE;
    }

    /**
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $spaManifestPath = FCHUB_PAYMENT_PLANS_PATH . self::SPA_MANIFEST_RELATIVE_PATH;
        if (is_file($spaManifestPath)) {
            $json = file_get_contents($spaManifestPath);
            if (is_string($json) && $json !== '') {
                $decoded = json_decode($json, true);
                if (is_array($decoded) && is_array($decoded[self::ENTRY] ?? null)) {
                    return $decoded;
                }
            }
        }

        return $this->adminAssets->manifest();
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return array_merge(
            $this->adminAssets->context(),
            [
                'fluentCartProductRoute' => true,
            ],
        );
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>|null
     */
    private function entry(array $manifest): ?array
    {
        $entry = $manifest[self::ENTRY] ?? null;

        return is_array($entry) ? $entry : null;
    }

    /**
     * @param mixed $cssFiles
     */
    private function enqueueStyles(mixed $cssFiles): void
    {
        if (! is_array($cssFiles)) {
            return;
        }

        foreach ($cssFiles as $index => $cssFile) {
            if (! is_string($cssFile) || $cssFile === '') {
                continue;
            }

            wp_enqueue_style(
                $index === 0 ? self::SCRIPT_HANDLE : self::SCRIPT_HANDLE . '-' . $index,
                FCHUB_PAYMENT_PLANS_URL . 'assets/admin/' . ltrim($cssFile, '/'),
                [],
                FCHUB_PAYMENT_PLANS_VERSION,
            );
        }
    }

    private function bootScript(): string
    {
        $context = wp_json_encode(
            $this->context(),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
        );

        return 'window.fchubPaymentPlansAdmin = ' . ($context ?: '{}') . ';';
    }
}
