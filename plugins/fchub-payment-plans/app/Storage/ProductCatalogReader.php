<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

/**
 * Queries and caches FluentCart product summaries, active variations, default
 * variation mappings, and batch shop-card candidates.
 */
final class ProductCatalogReader
{
    /** @var array<int, array{id:int,price:int|null,min_price:int|null,max_price:int|null,price_label:string,currency:string,variation_type:string}> */
    private array $summaryCache = [];

    /** @var array<int, int|null> */
    private array $defaultVariationCache = [];

    /** @var array<int, array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}|null> */
    private array $variationMetaCache = [];

    /** @var array<int, list<array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}>> */
    private array $activeVariationsCache = [];

    /** @var array<int, int|null> */
    private array $productIdForVariationCache = [];

    public function __construct(private ?\wpdb $wpdb = null)
    {
    }

    public function flushCache(?int $productId = null): void
    {
        if ($productId === null) {
            $this->summaryCache = [];
            $this->defaultVariationCache = [];
            $this->variationMetaCache = [];
            $this->activeVariationsCache = [];
            $this->productIdForVariationCache = [];

            return;
        }

        unset(
            $this->summaryCache[$productId],
            $this->defaultVariationCache[$productId],
            $this->activeVariationsCache[$productId],
        );

        foreach ($this->variationMetaCache as $variationId => $meta) {
            if ($meta === null || $meta['post_id'] === $productId) {
                unset($this->variationMetaCache[$variationId]);
            }
        }

        foreach ($this->productIdForVariationCache as $variationId => $mappedProductId) {
            if ($mappedProductId === null || $mappedProductId === $productId) {
                unset($this->productIdForVariationCache[$variationId]);
            }
        }
    }

    /**
     * @return array{id:int,price:int|null,min_price:int|null,max_price:int|null,price_label:string,currency:string,variation_type:string}
     */
    public function productSummary(int $productId): array
    {
        if (isset($this->summaryCache[$productId])) {
            return $this->summaryCache[$productId];
        }

        $summary = $this->wpdbOrNull() !== null
            ? $this->productSummaryFromDatabase($productId)
            : ($this->productSummaryFromModel($productId) ?? ['min_price' => null, 'max_price' => null, 'variation_type' => '']);

        return $this->summaryCache[$productId] = $this->formatProductSummary($productId, $summary);
    }

    public function productPriceMinor(int $productId): ?int
    {
        $price = $this->productSummary($productId)['price'];

        return is_int($price) && $price > 0 ? $price : null;
    }

    public function variationPriceMinor(int $variationId): ?int
    {
        $meta = $this->variationMeta($variationId);

        return $meta['item_price'] ?? null;
    }

    /**
     * @return array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}|null
     */
    public function variationMeta(int $variationId): ?array
    {
        if ($variationId <= 0) {
            return null;
        }

        if (array_key_exists($variationId, $this->variationMetaCache)) {
            return $this->variationMetaCache[$variationId];
        }

        $wpdb = $this->wpdb();
        $variationTable = $wpdb->prefix . 'fct_product_variations';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, post_id, item_price, payment_type, variation_title FROM {$variationTable} WHERE id = %d AND item_status = %s LIMIT 1",
            $variationId,
            'active',
        ), ARRAY_A);

        if (! is_array($row) || $row === []) {
            return $this->variationMetaCache[$variationId] = null;
        }

        $meta = $this->hydrateVariationRow($row, $variationId);
        if ($meta !== null && $meta['post_id'] > 0) {
            $this->productIdForVariationCache[$variationId] = $meta['post_id'];
        }

        return $this->variationMetaCache[$variationId] = $meta;
    }

    /**
     * @return list<array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}>
     */
    public function activeVariationsForProduct(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }

        if (isset($this->activeVariationsCache[$productId])) {
            return $this->activeVariationsCache[$productId];
        }

        $wpdb = $this->wpdb();
        $variationTable = $wpdb->prefix . 'fct_product_variations';
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, post_id, item_price, payment_type, variation_title FROM {$variationTable} WHERE post_id = %d AND item_status = %s ORDER BY id ASC",
            $productId,
            'active',
        ), ARRAY_A);

        $variations = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $meta = $this->hydrateVariationRow($row, 0, $productId);
            if ($meta === null) {
                continue;
            }

            $this->variationMetaCache[$meta['id']] = $meta;
            $this->productIdForVariationCache[$meta['id']] = $meta['post_id'];
            $variations[] = $meta;
        }

        return $this->activeVariationsCache[$productId] = $variations;
    }

    /**
     * Batch-loads product summaries and active variations for the given product IDs
     * so shop archive badges avoid N+1 database queries.
     *
     * @param list<int> $productIds
     */
    public function preloadSummaries(array $productIds): void
    {
        $missing = array_values(array_unique(array_filter(
            $productIds,
            fn (int $id): bool => $id > 0 && ! isset($this->summaryCache[$id]),
        )));

        if ($missing === [] || $this->wpdbOrNull() === null) {
            return;
        }

        $detailsByProduct = $this->batchLoadProductDetails($missing);
        $variationsByProduct = $this->batchLoadActiveVariations($missing);

        foreach ($missing as $productId) {
            $detailSummary = $this->summaryFromProductDetail($detailsByProduct[$productId] ?? []);
            $activeVariations = array_values($variationsByProduct[$productId] ?? []);
            $this->activeVariationsCache[$productId] = $activeVariations;

            $eligiblePrices = [];
            foreach ($activeVariations as $variation) {
                if ($variation['payment_type'] !== 'subscription' && $variation['item_price'] > 0) {
                    $eligiblePrices[] = $variation['item_price'];
                }
            }

            if ($eligiblePrices !== []) {
                $variationType = $detailSummary['variation_type'];
                if ($variationType === '' && count($activeVariations) > 1) {
                    $variationType = 'simple_variations';
                }

                $this->summaryCache[$productId] = $this->formatProductSummary($productId, [
                    'min_price' => min($eligiblePrices),
                    'max_price' => max($eligiblePrices),
                    'variation_type' => $variationType,
                ]);
                continue;
            }

            $this->summaryCache[$productId] = $this->formatProductSummary($productId, $detailSummary);
        }
    }

    /**
     * Batch-load default variation data for enabled simple products so shop card
     * choice detection executes O(1) queries regardless of catalog size.
     *
     * @param list<int> $enabledIds
     * @return list<array{product_id:int,variation_id:int,item_price:int,payment_type:string,currency:string}>
     */
    public function shopCardCandidates(array $enabledIds): array
    {
        if ($enabledIds === []) {
            return [];
        }

        $detailsByProduct = $this->batchLoadProductDetails($enabledIds);
        $simpleIds = [];
        foreach ($enabledIds as $productId) {
            $detail = $detailsByProduct[$productId] ?? [];
            $variationType = is_scalar($detail['variation_type'] ?? null) ? (string) $detail['variation_type'] : '';
            if ($variationType === '' || $variationType === 'simple') {
                $simpleIds[] = $productId;
            }
        }

        if ($simpleIds === []) {
            return [];
        }

        $variationsByProduct = $this->batchLoadActiveVariations($simpleIds);
        $currency = $this->currency();
        $candidates = [];

        foreach ($simpleIds as $productId) {
            $productVariations = $variationsByProduct[$productId] ?? [];
            $this->activeVariationsCache[$productId] = array_values($productVariations);

            $defaultId = $this->defaultVariationCache[$productId] ?? null;
            $selected = ($defaultId !== null && isset($productVariations[$defaultId]))
                ? $productVariations[$defaultId]
                : ($productVariations !== [] ? reset($productVariations) : null);

            if ($selected === null) {
                continue;
            }

            $this->defaultVariationCache[$productId] = $selected['id'];
            $candidates[] = [
                'product_id' => $productId,
                'variation_id' => $selected['id'],
                'item_price' => $selected['item_price'],
                'payment_type' => $selected['payment_type'],
                'currency' => $currency,
            ];
        }

        return $candidates;
    }

    /**
     * @param list<int> $productIds
     * @return array<int, array<string, mixed>>
     */
    private function batchLoadProductDetails(array $productIds): array
    {
        $wpdb = $this->wpdb();
        $placeholders = implode(', ', array_fill(0, count($productIds), '%d'));
        $detailTable = $wpdb->prefix . 'fct_product_details';
        $detailRows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, min_price, max_price, variation_type, default_variation_id FROM {$detailTable} WHERE post_id IN ({$placeholders})",
            ...$productIds,
        ), ARRAY_A);

        $detailsByProduct = [];
        foreach ($detailRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $postId = $this->positiveNullableInt($row['post_id'] ?? null);
            if ($postId === null) {
                continue;
            }

            $detailsByProduct[$postId] = $row;
            $defaultId = $this->positiveNullableInt($row['default_variation_id'] ?? null);
            if ($defaultId !== null) {
                $this->defaultVariationCache[$postId] = $defaultId;
            }
        }

        return $detailsByProduct;
    }

    /**
     * @param list<int> $productIds
     * @return array<int, array<int, array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}>>
     */
    private function batchLoadActiveVariations(array $productIds): array
    {
        $wpdb = $this->wpdb();
        $placeholders = implode(', ', array_fill(0, count($productIds), '%d'));
        $variationTable = $wpdb->prefix . 'fct_product_variations';
        $variationRows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, post_id, item_price, payment_type, variation_title FROM {$variationTable} WHERE post_id IN ({$placeholders}) AND item_status = %s ORDER BY id ASC",
            ...array_merge($productIds, ['active']),
        ), ARRAY_A);

        $variationsByProduct = [];
        foreach ($variationRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $meta = $this->hydrateVariationRow($row, 0);
            if ($meta === null || $meta['post_id'] <= 0) {
                continue;
            }

            $this->variationMetaCache[$meta['id']] = $meta;
            $this->productIdForVariationCache[$meta['id']] = $meta['post_id'];
            $variationsByProduct[$meta['post_id']][$meta['id']] = $meta;
        }

        return $variationsByProduct;
    }

    public function productIdForVariation(int $variationId): ?int
    {
        if ($variationId <= 0) {
            return null;
        }

        if (array_key_exists($variationId, $this->productIdForVariationCache)) {
            return $this->productIdForVariationCache[$variationId];
        }

        $wpdb = $this->wpdb();
        $variationTable = $wpdb->prefix . 'fct_product_variations';
        $productId = $wpdb->get_var($wpdb->prepare(
            "SELECT post_id FROM {$variationTable} WHERE id = %d LIMIT 1",
            $variationId,
        ));

        return $this->productIdForVariationCache[$variationId] = $this->positiveNullableInt($productId);
    }

    public function defaultVariationId(int $productId): ?int
    {
        if ($productId <= 0) {
            return null;
        }

        if (array_key_exists($productId, $this->defaultVariationCache)) {
            return $this->defaultVariationCache[$productId];
        }

        $wpdb = $this->wpdbOrNull();
        if ($wpdb !== null) {
            $detailTable = $wpdb->prefix . 'fct_product_details';
            $defaultVariationId = $this->positiveNullableInt($wpdb->get_var($wpdb->prepare(
                "SELECT default_variation_id FROM {$detailTable} WHERE post_id = %d LIMIT 1",
                $productId,
            )));

            if ($defaultVariationId !== null) {
                return $this->defaultVariationCache[$productId] = $defaultVariationId;
            }

            $variationTable = $wpdb->prefix . 'fct_product_variations';
            $fallbackVariationId = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$variationTable} WHERE post_id = %d AND item_status = %s ORDER BY id ASC LIMIT 1",
                $productId,
                'active',
            ));

            return $this->defaultVariationCache[$productId] = $this->positiveNullableInt($fallbackVariationId);
        }

        $product = $this->findProduct($productId);
        if ($product !== null) {
            $payload = $this->arrayOrNull($product) ?? [];
            $detail = $this->arrayOrNull($payload['detail'] ?? null);
            $defaultId = $this->positiveNullableInt($detail['default_variation_id'] ?? null);

            if ($defaultId !== null) {
                return $this->defaultVariationCache[$productId] = $defaultId;
            }

            $variants = $payload['variants'] ?? [];
            if (is_array($variants)) {
                foreach ($variants as $variant) {
                    if (! is_array($variant)) {
                        continue;
                    }

                    $variantId = $this->positiveNullableInt($variant['id'] ?? null);
                    if ($variantId !== null) {
                        return $this->defaultVariationCache[$productId] = $variantId;
                    }
                }
            }
        }

        return $this->defaultVariationCache[$productId] = null;
    }

    /**
     * @return array{min_price:int|null,max_price:int|null,variation_type:string}|null
     */
    private function productSummaryFromModel(int $productId): ?array
    {
        $product = $this->findProduct($productId);
        if ($product === null) {
            return null;
        }

        $payload = $this->arrayOrNull($product) ?? [];
        $detail = $this->arrayOrNull($payload['detail'] ?? null);

        return $detail !== null ? $this->summaryFromProductDetail($detail) : null;
    }

    /**
     * @return array{min_price:int|null,max_price:int|null,variation_type:string}
     */
    private function productSummaryFromDatabase(int $productId): array
    {
        $wpdb = $this->wpdb();
        $detailTable = $wpdb->prefix . 'fct_product_details';
        $detail = $wpdb->get_row($wpdb->prepare(
            "SELECT min_price, max_price, variation_type FROM {$detailTable} WHERE post_id = %d LIMIT 1",
            $productId,
        ), ARRAY_A);
        $detailSummary = $this->summaryFromProductDetail(is_array($detail) ? $detail : []);

        $activeVariations = $this->activeVariationsForProduct($productId);
        $eligiblePrices = [];

        foreach ($activeVariations as $variation) {
            if ($variation['payment_type'] !== 'subscription' && $variation['item_price'] > 0) {
                $eligiblePrices[] = $variation['item_price'];
            }
        }

        if ($eligiblePrices !== []) {
            $variationType = $detailSummary['variation_type'];
            if ($variationType === '' && count($activeVariations) > 1) {
                $variationType = 'simple_variations';
            }

            return [
                'min_price' => min($eligiblePrices),
                'max_price' => max($eligiblePrices),
                'variation_type' => $variationType,
            ];
        }

        if ($detailSummary['min_price'] !== null || $detailSummary['max_price'] !== null) {
            return $detailSummary;
        }

        $variationTable = $wpdb->prefix . 'fct_product_variations';
        $variation = $wpdb->get_row($wpdb->prepare(
            "SELECT MIN(item_price) AS min_price, MAX(item_price) AS max_price FROM {$variationTable} WHERE post_id = %d AND item_status = %s",
            $productId,
            'active',
        ), ARRAY_A);

        return $this->summaryFromProductDetail(is_array($variation) ? $variation : []);
    }

    /**
     * @param array<string, mixed> $detail
     * @return array{min_price:int|null,max_price:int|null,variation_type:string}
     */
    private function summaryFromProductDetail(array $detail): array
    {
        $minPrice = $this->positiveNullableInt($detail['min_price'] ?? null);
        $maxPrice = $this->positiveNullableInt($detail['max_price'] ?? null) ?? $minPrice;

        return [
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'variation_type' => is_scalar($detail['variation_type'] ?? null) ? (string) $detail['variation_type'] : '',
        ];
    }

    /**
     * @param array{min_price:int|null,max_price:int|null,variation_type:string} $summary
     * @return array{id:int,price:int|null,min_price:int|null,max_price:int|null,price_label:string,currency:string,variation_type:string}
     */
    private function formatProductSummary(int $productId, array $summary): array
    {
        $price = $summary['min_price'];
        $maxPrice = $summary['max_price'] ?? $price;

        return [
            'id' => $productId,
            'price' => is_int($price) && $price > 0 ? $price : null,
            'min_price' => is_int($price) && $price > 0 ? $price : null,
            'max_price' => is_int($maxPrice) && $maxPrice > 0 ? $maxPrice : null,
            'price_label' => $this->priceLabel($price, $maxPrice),
            'currency' => $this->currency(),
            'variation_type' => $summary['variation_type'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}|null
     */
    private function hydrateVariationRow(array $row, int $fallbackVariationId = 0, int $fallbackProductId = 0): ?array
    {
        $id = $this->positiveNullableInt($row['id'] ?? ($fallbackVariationId > 0 ? $fallbackVariationId : null));
        $price = $this->positiveNullableInt($row['item_price'] ?? null);
        if ($id === null || $price === null) {
            return null;
        }

        $paymentType = is_scalar($row['payment_type'] ?? null) && trim((string) $row['payment_type']) !== ''
            ? sanitize_key((string) $row['payment_type'])
            : 'onetime';

        return [
            'id' => $id,
            'post_id' => (int) ($row['post_id'] ?? $fallbackProductId),
            'item_price' => $price,
            'payment_type' => $paymentType,
            'variation_title' => is_scalar($row['variation_title'] ?? null) ? trim((string) $row['variation_title']) : '',
        ];
    }

    private function priceLabel(?int $minPrice, ?int $maxPrice): string
    {
        if ($minPrice === null || $minPrice <= 0) {
            return '';
        }

        if ($maxPrice === null || $maxPrice <= 0 || $maxPrice === $minPrice) {
            return $this->formatPrice($minPrice);
        }

        return $this->formatPrice($minPrice) . ' - ' . $this->formatPrice($maxPrice);
    }

    private function formatPrice(int $amount): string
    {
        if (
            class_exists('\\FluentCart\\Api\\CurrencySettings')
            && is_callable(['\\FluentCart\\Api\\CurrencySettings', 'getFormattedPrice'])
        ) {
            return html_entity_decode(
                strip_tags((string) \FluentCart\Api\CurrencySettings::getFormattedPrice($amount)),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8',
            );
        }

        return number_format($amount / 100, 2) . ' ' . $this->currency();
    }

    private function currency(): string
    {
        if (
            class_exists('\\FluentCart\\Api\\CurrencySettings')
            && is_callable(['\\FluentCart\\Api\\CurrencySettings', 'get'])
        ) {
            $currency = \FluentCart\Api\CurrencySettings::get('currency');

            if (is_scalar($currency) && trim((string) $currency) !== '') {
                return strtoupper((string) $currency);
            }
        }

        return 'EUR';
    }

    private function findProduct(int $productId): mixed
    {
        if (
            $this->wpdb !== null
            || ! class_exists('\\FluentCart\\App\\Models\\Product')
            || ! is_callable(['\\FluentCart\\App\\Models\\Product', 'query'])
        ) {
            return null;
        }

        $query = \FluentCart\App\Models\Product::query();

        return method_exists($query, 'find') ? $query->find($productId) : null;
    }

    private function positiveNullableInt(mixed $value): ?int
    {
        if (! is_numeric($value)) {
            return null;
        }

        $number = (int) round((float) $value);

        return $number > 0 ? $number : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function arrayOrNull(mixed $value): ?array
    {
        if (is_object($value) && method_exists($value, 'toArray')) {
            $value = $value->toArray();
        }

        return is_array($value) ? $value : null;
    }

    private function wpdbOrNull(): ?\wpdb
    {
        if ($this->wpdb !== null) {
            return $this->wpdb;
        }

        global $wpdb;

        if ($wpdb instanceof \wpdb) {
            $this->wpdb = $wpdb;

            return $this->wpdb;
        }

        return null;
    }

    private function wpdb(): \wpdb
    {
        $wpdb = $this->wpdbOrNull();

        if (! $wpdb instanceof \wpdb) {
            throw new \RuntimeException('WordPress database connection is not available.');
        }

        return $wpdb;
    }
}
