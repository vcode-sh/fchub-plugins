<?php

declare(strict_types=1);

namespace FChubWishlist\Storage\Queries;

defined('ABSPATH') || exit;

class WishlistItemsQuery
{
    private string $itemsTable;
    private string $listsTable;
    private string $variationsTable;
    private string $detailsTable;

    public function __construct()
    {
        global $wpdb;
        $this->itemsTable = $wpdb->prefix . 'fchub_wishlist_items';
        $this->listsTable = $wpdb->prefix . 'fchub_wishlist_lists';
        $this->variationsTable = $wpdb->prefix . 'fct_product_variations';
        $this->detailsTable = $wpdb->prefix . 'fct_product_details';
    }

    public function getItemsForUser(int $userId, int $page = 1, int $perPage = 20): array
    {
        return $this->getItemsForListOwner('l.user_id = %d', [$userId], $page, $perPage);
    }

    public function getItemsForGuest(string $sessionHash, int $page = 1, int $perPage = 20): array
    {
        return $this->getItemsForListOwner('l.session_hash = %s AND l.user_id IS NULL', [$sessionHash], $page, $perPage);
    }

    public function getProductIdsInWishlist(int $wishlistId): array
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Status responses require the current wishlist item set after any toggle.
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT product_id, variant_id FROM %i WHERE wishlist_id = %d',
            $this->itemsTable,
            $wishlistId
        ), ARRAY_A);

        return array_map(
            static fn(array $row): array => ['product_id' => (int) $row['product_id'], 'variant_id' => (int) $row['variant_id']],
            $rows ?: []
        );
    }

    public function getItemsWithProductData(int $wishlistId): array
    {
        // A per-page of zero drops the LIMIT clause and skips SELECT COUNT(*).
        return $this->getItemsWithProductDataPaginated($wishlistId, 1, 0)['items'];
    }

    public function getItemsWithProductDataPaginated(int $wishlistId, int $page = 1, int $perPage = 20): array
    {
        return $this->runItemsQuery('%i i', [$this->itemsTable], 'i.wishlist_id = %d', [$wishlistId], $page, $perPage, true);
    }

    private function getItemsForListOwner(string $whereClause, array $params, int $page, int $perPage): array
    {
        return $this->runItemsQuery(
            '%i i INNER JOIN %i l ON i.wishlist_id = l.id',
            [$this->itemsTable, $this->listsTable],
            $whereClause,
            $params,
            $page,
            $perPage,
            false
        );
    }

    private function runItemsQuery(
        string $fromClause,
        array $fromTables,
        string $whereClause,
        array $whereParams,
        int $page,
        int $perPage,
        bool $applyItemFilter
    ): array {
        global $wpdb;

        $total = 0;
        if ($perPage > 0) {
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Private clauses select a fixed owner mode; counts must be live.
            $total = (int) $wpdb->get_var($wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Private clauses contain only fixed SQL and %i placeholders.
                "SELECT COUNT(*) FROM {$fromClause} WHERE {$whereClause}",
                ...array_merge($fromTables, $whereParams)
            ));
        }

        $queryParams = array_merge($fromTables, [$wpdb->posts, $this->detailsTable, $this->variationsTable], $whereParams);
        $limitClause = '';
        if ($perPage > 0) {
            $limitClause = ' LIMIT %d OFFSET %d';
            $queryParams[] = $perPage;
            $queryParams[] = max(0, ($page - 1) * $perPage);
        }

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Private clauses select a fixed owner mode; item rows must be live.
        $rows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Private clauses contain only fixed SQL and %i placeholders.
            'SELECT i.*, p.post_title AS product_title, p.post_status AS product_status, '
            . 'p.post_type AS product_type, p.post_name AS product_slug, v.id AS resolved_variant_id, '
            . 'v.variation_title AS variant_title, v.item_price AS current_price, '
            . 'v.item_status AS variant_status, v.sku AS variant_sku '
            . "FROM {$fromClause} " // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Private fixed SQL.
            . 'LEFT JOIN %i p ON i.product_id = p.ID '
            . 'LEFT JOIN %i pd ON pd.post_id = i.product_id '
            . 'LEFT JOIN %i v ON ((i.variant_id > 0 AND v.id = i.variant_id) '
            . "OR (i.variant_id = 0 AND pd.default_variation_id > 0 AND v.id = pd.default_variation_id AND v.item_status = 'active')) "
            . "WHERE {$whereClause} " // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Private fixed SQL.
            . "ORDER BY i.created_at DESC{$limitClause}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Private fixed SQL.
            ...$queryParams
        ), ARRAY_A);

        $rows = $this->fillFallbackVariants($rows ?: []);

        return [
            'items' => array_map(
                fn(array $row): array => $applyItemFilter
                    ? apply_filters('fchub_wishlist/item_data', $this->hydrateWithProduct($row))
                    : $this->hydrateWithProduct($row),
                $rows
            ),
            'total' => $perPage > 0 ? $total : count($rows),
        ];
    }

    /**
     * Bounded fallback query only for items with no explicit or default variation.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function fillFallbackVariants(array $rows): array
    {
        $missingIds = [];
        foreach ($rows as $row) {
            if (
                (int) ($row['variant_id'] ?? 0) === 0
                && ($row['variant_status'] ?? '') !== 'active'
                && !empty($row['product_status'])
            ) {
                $missingIds[] = (int) $row['product_id'];
            }
        }
        $missingIds = array_values(array_unique(array_filter($missingIds)));
        if ($missingIds === []) {
            return $rows;
        }

        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($missingIds), '%d'));

        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Bounded fallback for items with no explicit or default variation.
        $fallbackRows = $wpdb->get_results($wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic %d list matches $missingIds.
            "SELECT post_id, variation_title, item_price, item_status, sku FROM %i
             WHERE item_status = 'active' AND post_id IN ({$placeholders}) ORDER BY serial_index ASC, id ASC",
            $this->variationsTable,
            ...$missingIds
        ), ARRAY_A);

        $byProduct = [];
        foreach ($fallbackRows ?: [] as $v) {
            if (!empty($v['post_id'])) {
                $byProduct[(int) $v['post_id']] ??= $v;
            }
        }

        foreach ($rows as &$row) {
            $pid = (int) $row['product_id'];
            if (
                (int) ($row['variant_id'] ?? 0) === 0
                && ($row['variant_status'] ?? '') !== 'active'
                && isset($byProduct[$pid])
            ) {
                $row['variant_title'] = $byProduct[$pid]['variation_title'] ?? '';
                $row['current_price'] = $byProduct[$pid]['item_price'] ?? 0;
                $row['variant_status'] = $byProduct[$pid]['item_status'] ?? '';
                $row['variant_sku'] = $byProduct[$pid]['sku'] ?? '';
            }
        }
        unset($row);

        return $rows;
    }

    private function hydrateWithProduct(array $row): array
    {
        unset($row['resolved_variant_id']);
        $row['id'] = (int) $row['id'];
        $row['wishlist_id'] = (int) $row['wishlist_id'];
        $row['product_id'] = (int) $row['product_id'];
        $row['variant_id'] = (int) $row['variant_id'];
        $row['price_at_addition'] = (float) $row['price_at_addition'];
        $row['product_title'] = $row['product_title'] ?? '';
        $row['product_status'] = $row['product_status'] ?? '';
        $row['product_type'] = $row['product_type'] ?? '';
        $row['product_slug'] = $row['product_slug'] ?? '';
        $row['variant_title'] = $row['variant_title'] ?? '';
        $row['current_price'] = isset($row['current_price']) ? (float) $row['current_price'] : 0.0;
        $row['variant_status'] = $row['variant_status'] ?? '';
        $row['variant_sku'] = $row['variant_sku'] ?? '';
        return $row;
    }
}
