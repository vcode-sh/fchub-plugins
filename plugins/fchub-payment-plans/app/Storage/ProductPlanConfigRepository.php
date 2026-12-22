<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Support\Json;

/**
 * Persists and caches per-product payment-plan configurations in fct_product_meta,
 * delegating FluentCart catalog/variation queries to ProductCatalogReader.
 */
final class ProductPlanConfigRepository
{
    private const TRANSIENT_TTL = 3600;

    /** @var array<int, array<string, mixed>> */
    private array $configCache = [];

    /** @var list<int>|null */
    private ?array $enabledIdsCache = null;

    private readonly ProductCatalogReader $catalog;

    public function __construct(
        private ?\wpdb $wpdb = null,
        ?ProductCatalogReader $catalog = null,
    ) {
        $this->catalog = $catalog ?? new ProductCatalogReader($wpdb);
    }

    public function flushCache(?int $productId = null): void
    {
        if ($productId === null) {
            $this->configCache = [];
            $this->enabledIdsCache = null;
        } else {
            unset($this->configCache[$productId]);
            $this->enabledIdsCache = null;
        }

        $this->catalog->flushCache($productId);
    }

    public static function invalidateTransients(): void
    {
        if (! function_exists('delete_transient')) {
            return;
        }

        delete_transient(Constants::TRANSIENT_ENABLED_PRODUCTS);
        delete_transient(Constants::TRANSIENT_SHOP_CARD_CHOICES);
    }

    /**
     * @return array<string, mixed>
     */
    public function load(int $productId): array
    {
        if ($productId <= 0) {
            return [];
        }

        if (array_key_exists($productId, $this->configCache)) {
            return $this->configCache[$productId];
        }

        if ($this->wpdbOrNull() !== null) {
            return $this->configCache[$productId] = $this->loadViaWpdb($productId);
        }

        if ($this->hasFluentCartProductModel()) {
            $product = $this->findProduct($productId);

            if (! is_object($product) || ! method_exists($product, 'getProductMeta')) {
                return $this->configCache[$productId] = [];
            }

            return $this->configCache[$productId] = Json::decodeArray($product->getProductMeta(
                Constants::PRODUCT_META_KEY,
                Constants::PRODUCT_META_OBJECT_TYPE,
                '',
            ));
        }

        return $this->configCache[$productId] = [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getForProduct(int $productId): array
    {
        return $this->load($productId);
    }

    /**
     * @param array<string, mixed> $config
     */
    public function save(int $productId, array $config): bool
    {
        $encoded = Json::encodeArray($config);
        $saved = false;

        if ($this->wpdbOrNull() !== null) {
            $saved = $this->saveViaWpdb($productId, $encoded);
        } elseif ($this->hasFluentCartProductModel()) {
            $product = $this->findProduct($productId);

            if (! is_object($product) || ! method_exists($product, 'updateProductMeta')) {
                return false;
            }

            $product->updateProductMeta(
                Constants::PRODUCT_META_KEY,
                $encoded,
                Constants::PRODUCT_META_OBJECT_TYPE,
            );

            $saved = true;
        }

        if ($saved) {
            $this->flushCache($productId);
            self::invalidateTransients();
        }

        return $saved;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>|null
     */
    public function saveForProduct(int $productId, array $config): ?array
    {
        return $this->save($productId, $config) ? $config : null;
    }

    /**
     * @return array{id:int,price:int|null,min_price:int|null,max_price:int|null,price_label:string,currency:string,variation_type:string}
     */
    public function productSummary(int $productId): array
    {
        return $this->catalog->productSummary($productId);
    }

    public function productPriceMinor(int $productId): ?int
    {
        return $this->catalog->productPriceMinor($productId);
    }

    public function variationPriceMinor(int $variationId): ?int
    {
        return $this->catalog->variationPriceMinor($variationId);
    }

    /**
     * @return array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}|null
     */
    public function variationMeta(int $variationId): ?array
    {
        return $this->catalog->variationMeta($variationId);
    }

    /**
     * @return list<array{id:int,post_id:int,item_price:int,payment_type:string,variation_title:string}>
     */
    public function activeVariationsForProduct(int $productId): array
    {
        return $this->catalog->activeVariationsForProduct($productId);
    }

    /**
     * @return list<int>
     */
    public function enabledProductIds(): array
    {
        if ($this->enabledIdsCache !== null) {
            return $this->enabledIdsCache;
        }

        if (function_exists('get_transient')) {
            $cached = get_transient(Constants::TRANSIENT_ENABLED_PRODUCTS);
            if (is_array($cached)) {
                return $this->enabledIdsCache = array_values(array_filter(
                    array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $cached),
                    static fn (int $id): bool => $id > 0,
                ));
            }
        }

        $wpdb = $this->wpdb();
        $table = $this->productMetaTable();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT object_id, meta_value FROM {$table} WHERE object_type = %s AND meta_key = %s",
            Constants::PRODUCT_META_OBJECT_TYPE,
            Constants::PRODUCT_META_KEY,
        ), ARRAY_A);

        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $productId = is_numeric($row['object_id'] ?? null) ? (int) round((float) $row['object_id']) : 0;
            if ($productId <= 0) {
                continue;
            }

            $config = Json::decodeArray($row['meta_value'] ?? '');
            $this->configCache[$productId] = $config;
            if (! empty($config['enabled'])) {
                $ids[$productId] = $productId;
            }
        }

        $result = array_values($ids);
        $this->enabledIdsCache = $result;

        if (function_exists('set_transient')) {
            set_transient(Constants::TRANSIENT_ENABLED_PRODUCTS, $result, self::TRANSIENT_TTL);
        }

        return $result;
    }

    /**
     * Batch-loads plan configurations and catalog summaries for the given product IDs
     * so shop archive card rendering avoids N+1 queries.
     *
     * @param list<int> $productIds
     */
    public function preloadProducts(array $productIds): void
    {
        $ids = array_values(array_unique(array_filter(
            $productIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return;
        }

        $missingConfigs = array_values(array_filter(
            $ids,
            fn (int $id): bool => ! array_key_exists($id, $this->configCache),
        ));

        if ($missingConfigs !== [] && $this->wpdbOrNull() !== null) {
            $wpdb = $this->wpdb();
            $table = $this->productMetaTable();
            $placeholders = implode(', ', array_fill(0, count($missingConfigs), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT object_id, meta_value FROM {$table} WHERE object_id IN ({$placeholders}) AND object_type = %s AND meta_key = %s ORDER BY id ASC",
                ...array_merge($missingConfigs, [Constants::PRODUCT_META_OBJECT_TYPE, Constants::PRODUCT_META_KEY]),
            ), ARRAY_A);

            foreach ($missingConfigs as $productId) {
                $this->configCache[$productId] = [];
            }

            // Real WordPress wpdb::get_results() can return null on DB error even though test stubs narrow to array.
            // @phpstan-ignore function.alreadyNarrowedType
            if (is_array($rows)) {
                foreach ($rows as $row) {
                    if (! is_array($row)) {
                        continue;
                    }

                    $productId = is_numeric($row['object_id'] ?? null) ? (int) round((float) $row['object_id']) : 0;
                    if ($productId > 0) {
                        $this->configCache[$productId] = Json::decodeArray($row['meta_value'] ?? '');
                    }
                }
            }
        }

        $this->catalog->preloadSummaries($ids);
    }

    /**
     * @return list<array{product_id:int,variation_id:int,item_price:int,payment_type:string,currency:string}>
     */
    public function shopCardCandidates(): array
    {
        return $this->catalog->shopCardCandidates($this->enabledProductIds());
    }

    public function productIdForVariation(int $variationId): ?int
    {
        return $this->catalog->productIdForVariation($variationId);
    }

    public function defaultVariationId(int $productId): ?int
    {
        return $this->catalog->defaultVariationId($productId);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadVariationOverride(int $productId, int $variationId): array
    {
        $config = $this->load($productId);
        $overrides = Json::decodeArray($config['variation_overrides'] ?? []);
        $override = $overrides[(string) $variationId] ?? [];

        return Json::decodeArray($override);
    }

    /**
     * @param array<string, mixed> $override
     */
    public function saveVariationOverride(int $productId, int $variationId, array $override): bool
    {
        $config = $this->load($productId);
        $overrides = Json::decodeArray($config['variation_overrides'] ?? []);
        $overrides[(string) $variationId] = $override;
        $config['variation_overrides'] = $overrides;

        return $this->save($productId, $config);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadViaWpdb(int $productId): array
    {
        $wpdb = $this->wpdb();
        $table = $this->productMetaTable();
        $raw = $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$table} WHERE object_id = %d AND object_type = %s AND meta_key = %s ORDER BY id DESC LIMIT 1",
            $productId,
            Constants::PRODUCT_META_OBJECT_TYPE,
            Constants::PRODUCT_META_KEY,
        ));

        return Json::decodeArray($raw);
    }

    private function saveViaWpdb(int $productId, string $encoded): bool
    {
        $wpdb = $this->wpdb();
        $table = $this->productMetaTable();
        $now = gmdate('Y-m-d H:i:s');
        $id = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table} WHERE object_id = %d AND object_type = %s AND meta_key = %s ORDER BY id DESC LIMIT 1",
            $productId,
            Constants::PRODUCT_META_OBJECT_TYPE,
            Constants::PRODUCT_META_KEY,
        ));

        if ($id > 0) {
            return Sql::update($wpdb, $table, [
                'meta_value' => $encoded,
                'updated_at' => $now,
            ], [
                'id' => $id,
            ]);
        }

        Sql::insert($wpdb, $table, [
            'object_id' => $productId,
            'object_type' => Constants::PRODUCT_META_OBJECT_TYPE,
            'meta_key' => Constants::PRODUCT_META_KEY,
            'meta_value' => $encoded,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return true;
    }

    private function hasFluentCartProductModel(): bool
    {
        if ($this->wpdb !== null) {
            return false;
        }

        return class_exists('\\FluentCart\\App\\Models\\Product')
            && is_callable(['\\FluentCart\\App\\Models\\Product', 'query']);
    }

    private function findProduct(int $productId): mixed
    {
        $query = \FluentCart\App\Models\Product::query();

        return method_exists($query, 'find') ? $query->find($productId) : null;
    }

    private function productMetaTable(): string
    {
        return $this->wpdb()->prefix . 'fct_product_meta';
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
