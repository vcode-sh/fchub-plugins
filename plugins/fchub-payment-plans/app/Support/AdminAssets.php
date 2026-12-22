<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Support;

final class AdminAssets
{
    private const HANDLE = 'fchub-payment-plans-admin';

    /** @var list<string> */
    private static array $moduleHandles = [];

    /**
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $path = FCHUB_PAYMENT_PLANS_PATH . 'assets/admin/.vite/manifest.json';
        if (! is_file($path)) {
            return [];
        }

        $json = file_get_contents($path);
        if (! is_string($json) || $json === '') {
            return [];
        }

        $manifest = json_decode($json, true);

        return is_array($manifest) ? $manifest : [];
    }

    public function hasBuild(): bool
    {
        return $this->manifest() !== [];
    }

    public function enqueue(): ?string
    {
        $manifest = $this->manifest();
        $entry = $this->resolveEntry($manifest);
        if (! is_array($entry) || ! is_string($entry['file'] ?? null)) {
            return null;
        }

        $this->enqueueStyles($this->cssFilesForEntry($entry, $manifest));
        wp_enqueue_script(
            self::HANDLE,
            FCHUB_PAYMENT_PLANS_URL . 'assets/admin/' . ltrim($entry['file'], '/'),
            ['wp-i18n'],
            FCHUB_PAYMENT_PLANS_VERSION,
            true,
        );
        wp_add_inline_script(self::HANDLE, $this->bootScript(), 'before');
        wp_set_script_translations(self::HANDLE, Constants::TEXT_DOMAIN, FCHUB_PAYMENT_PLANS_PATH . 'languages');
        self::markHandleAsModule(self::HANDLE);

        return self::HANDLE;
    }

    public static function markHandleAsModule(string $handle): void
    {
        self::$moduleHandles[] = $handle;
        self::$moduleHandles = array_values(array_unique(self::$moduleHandles));
        self::ensureModuleScriptTags();
    }

    /**
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [
            'restRoot' => rest_url(Constants::REST_NAMESPACE . '/'),
            'productEndpoint' => rest_url(Constants::REST_NAMESPACE . '/products/'),
            'scheduleEndpoint' => rest_url(Constants::REST_NAMESPACE . '/schedules/'),
            'gatewayDiagnosticsEndpoint' => rest_url(Constants::REST_NAMESPACE . '/diagnostics/gateways'),
            'nonce' => wp_create_nonce('wp_rest'),
            'locale' => determine_locale(),
            'siteTimezone' => wp_timezone_string(),
            'adminPageUrl' => admin_url('admin.php?page=' . Constants::PLUGIN_SLUG),
            'defaultProductId' => $this->defaultProductId(),
            'pluginVersion' => FCHUB_PAYMENT_PLANS_VERSION,
            'currencyFormat' => $this->currencyFormat(),
        ];
    }

    /**
     * @return array{
     *     code: string,
     *     symbol: string,
     *     position: string,
     *     decimalSeparator: string,
     *     thousandSeparator: string,
     *     decimals: int
     * }
     */
    private function currencyFormat(): array
    {
        $defaults = [
            'code' => 'EUR',
            'symbol' => '€',
            'position' => 'before',
            'decimalSeparator' => '.',
            'thousandSeparator' => ',',
            'decimals' => 2,
        ];

        if (! class_exists('\\FluentCart\\Api\\CurrencySettings')) {
            return $defaults;
        }

        $getter = ['\\FluentCart\\Api\\CurrencySettings', 'get'];
        if (! is_callable($getter)) {
            return $defaults;
        }

        try {
            $settings = $getter();
        } catch (\Throwable) {
            return $defaults;
        }

        if (! is_array($settings)) {
            return $defaults;
        }

        $code = is_scalar($settings['currency'] ?? null)
            ? strtoupper(trim((string) $settings['currency']))
            : '';
        if ($code === '') {
            $code = $defaults['code'];
        }

        $rawSymbol = is_scalar($settings['currency_sign'] ?? null)
            ? trim((string) $settings['currency_sign'])
            : '';
        $symbol = $rawSymbol !== ''
            ? trim(html_entity_decode($rawSymbol, ENT_QUOTES | ENT_HTML5, 'UTF-8'))
            : $defaults['symbol'];

        $rawPosition = is_scalar($settings['currency_position'] ?? null)
            ? strtolower(trim((string) $settings['currency_position']))
            : 'before';
        $position = match ($rawPosition) {
            'after', 'right' => 'after',
            'before_space', 'iso_before', 'symbool_and_iso' => 'before_space',
            'after_space', 'iso_after', 'symbool_before_iso', 'symbool_after_iso' => 'after_space',
            default => 'before',
        };

        $rawDecimal = is_scalar($settings['decimal_separator'] ?? null)
            ? strtolower(trim((string) $settings['decimal_separator']))
            : 'dot';
        $decimalSeparator = ($rawDecimal === 'comma' || $rawDecimal === ',') ? ',' : '.';

        $thousandSeparator = $decimalSeparator === ',' ? '.' : ',';
        if (is_scalar($settings['thousand_separator'] ?? null)) {
            $rawThousand = trim((string) $settings['thousand_separator']);
            if ($rawThousand !== '') {
                $thousandSeparator = match (strtolower($rawThousand)) {
                    'comma' => ',',
                    'dot' => '.',
                    'space' => ' ',
                    'none' => '',
                    default => $rawThousand,
                };
            }
        }

        $decimals = ($settings['is_zero_decimal'] ?? false) ? 0 : 2;
        if (class_exists('\\FluentCart\\App\\Services\\Money')) {
            $decimalGetter = ['\\FluentCart\\App\\Services\\Money', 'getDecimals'];
            if (is_callable($decimalGetter)) {
                $resolvedDecimals = $decimalGetter($code);
                if (is_int($resolvedDecimals) && $resolvedDecimals >= 0) {
                    $decimals = $resolvedDecimals;
                }
            }
        }

        return [
            'code' => $code,
            'symbol' => $symbol,
            'position' => $position,
            'decimalSeparator' => $decimalSeparator,
            'thousandSeparator' => $thousandSeparator,
            'decimals' => $decimals,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    public function cssFilesForEntry(array $entry, array $manifest): array
    {
        return $this->collectCssFiles($entry, $manifest);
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
                $index === 0 ? self::HANDLE : self::HANDLE . '-' . $index,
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

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>|null
     */
    private function resolveEntry(array $manifest): ?array
    {
        if (isset($manifest['src/main.ts']) && is_array($manifest['src/main.ts'])) {
            return $manifest['src/main.ts'];
        }

        if (isset($manifest['index.html']) && is_array($manifest['index.html'])) {
            return $manifest['index.html'];
        }

        foreach ($manifest as $item) {
            if (is_array($item) && ($item['isEntry'] ?? false) === true && is_string($item['file'] ?? null)) {
                return $item;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $manifest
     * @param array<string, bool> $visited
     * @return list<string>
     */
    private function collectCssFiles(array $entry, array $manifest, array $visited = []): array
    {
        $files = [];
        $cssFiles = $entry['css'] ?? [];
        if (is_array($cssFiles)) {
            foreach ($cssFiles as $cssFile) {
                if (is_string($cssFile) && $cssFile !== '') {
                    $files[] = $cssFile;
                }
            }
        }

        $imports = $entry['imports'] ?? [];
        if (! is_array($imports)) {
            return array_values(array_unique($files));
        }

        foreach ($imports as $importKey) {
            if (! is_string($importKey) || isset($visited[$importKey]) || ! is_array($manifest[$importKey] ?? null)) {
                continue;
            }

            $files = array_merge(
                $files,
                $this->collectCssFiles($manifest[$importKey], $manifest, $visited + [$importKey => true]),
            );
        }

        return array_values(array_unique($files));
    }

    private function defaultProductId(): int
    {
        if (! isset($_GET['product_id'])) {
            return 0;
        }

        return absint(wp_unslash($_GET['product_id']));
    }

    private static function ensureModuleScriptTags(): void
    {
        static $filterRegistered = false;

        if ($filterRegistered) {
            return;
        }

        add_filter('script_loader_tag', static function (string $tag, string $handle): string {
            if (! in_array($handle, self::$moduleHandles, true)) {
                return $tag;
            }

            return preg_replace_callback(
                '/<script([^>]*)>/i',
                static function (array $matches): string {
                    $attributes = $matches[1];
                    if (! str_contains($attributes, 'src=') || str_contains($attributes, 'type=')) {
                        return $matches[0];
                    }

                    return '<script type="module" crossorigin' . $attributes . '>';
                },
                $tag,
            ) ?? $tag;
        }, 10, 2);

        $filterRegistered = true;
    }
}
