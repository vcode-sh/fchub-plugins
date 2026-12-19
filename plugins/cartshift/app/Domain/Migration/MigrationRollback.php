<?php

declare(strict_types=1);

namespace CartShift\Domain\Migration;

defined('ABSPATH') || exit;

use CartShift\Storage\IdMapRepository;
use CartShift\Storage\MigrationLogRepository;
use CartShift\Support\Constants;
use CartShift\Support\Enums\MigrationErrorCode;
use CartShift\Support\Logger;

final class MigrationRollback
{
    public function __construct(
        private readonly IdMapRepository $idMap,
        private readonly MigrationLogRepository $log,
    ) {
    }

    /**
     * Roll back all records created by a specific migration.
     *
     * @return array<string, int> Counts of deleted records per entity type.
     */
    public function rollback(string $migrationId): array
    {
        $stats = [];
        /** @var array<int, true> $candidateSurvivors */
        $candidateSurvivors = [];

        // Process one entity type at a time in dependency-safe order so a large
        // migration never holds every entity type's ID-map rows in RAM at once.
        foreach (Constants::ROLLBACK_ORDER as $entityType) {
            $mappings = $this->idMap->getCreatedByMigration($entityType, $migrationId);

            if ($mappings === []) {
                continue;
            }

            $parentIds = [];
            foreach ($mappings as $mapping) {
                $fcId = (int) $mapping->fc_id;
                if ($fcId > 0) {
                    $parentIds[$fcId] = true;
                }
            }
            $uniqueIds = array_keys($parentIds);

            // Capture parent products before deleting variations so linked
            // products that survive rollback can have their price range refreshed.
            if ($entityType === Constants::ENTITY_VARIATION && $uniqueIds !== []) {
                foreach ($this->variantParentProducts($uniqueIds) as $postId) {
                    $candidateSurvivors[$postId] = true;
                }
            }

            // Created products are deleted below, so exclude them from survivors.
            if ($entityType === Constants::ENTITY_PRODUCT) {
                foreach ($uniqueIds as $doomedProductId) {
                    unset($candidateSurvivors[$doomedProductId]);
                }
            }

            // Children first, while their parents' ids are still meaningful.
            $stats += $this->deleteOrphanChildrenFor($entityType, $uniqueIds, $migrationId);

            $count = $this->deleteEntityRecords($entityType, $mappings);

            if ($count > 0) {
                $stats[$entityType] = $count;

                $this->log->write(
                    $migrationId,
                    $entityType,
                    0,
                    'rollback',
                    sprintf('Rolled back %d %s record(s).', $count, $entityType),
                );
            }
        }

        // Last, because it reads what is left rather than what there was.
        $this->refreshSurvivingProducts(array_map('intval', array_keys($candidateSurvivors)), $migrationId);

        $this->idMap->deleteCreatedByMigration($migrationId);

        /** @see 'cartshift/migration/rolled_back' */
        do_action('cartshift/migration/rolled_back', $migrationId, $stats);

        return $stats;
    }

    /**
     * Resolve parent FluentCart product post IDs for variations about to be deleted.
     *
     * @param  list<int> $variationIds
     * @return list<int>
     */
    private function variantParentProducts(array $variationIds): array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'fct_product_variations';
        $parentsFound = [];

        foreach (array_chunk($variationIds, Constants::ROLLBACK_DELETE_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

            // Table name is derived from the prefix, ids are prepared. phpcs
            // cannot see through the interpolation.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $parents = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$table} WHERE id IN ({$placeholders})",
                ...$chunk,
            ));

            foreach ($parents as $parent) {
                $postId = (int) $parent;

                if ($postId > 0) {
                    $parentsFound[$postId] = true;
                }
            }
        }

        return array_map('intval', array_keys($parentsFound));
    }

    /**
     * Put each survivor's price range and stock availability back in agreement
     * with the variants it still has.
     *
     * Shares MigrationOrchestratorFactory's implementation rather than carrying
     * a second one: add and remove disagreeing about how a range is derived is
     * the class of bug this exists to close, not one worth reintroducing.
     *
     * A throw is caught per product. Rollback is what an owner reaches for when
     * a migration has already gone wrong, and aborting it halfway over one
     * product's detail row would leave them with the worse half of both
     * outcomes. The failure is logged as an error because the consequence is
     * real and silent — the storefront keeps advertising a price nobody can buy.
     *
     * @param list<int> $postIds
     */
    private function refreshSurvivingProducts(array $postIds, string $migrationId): void
    {
        if ($postIds === []) {
            return;
        }

        $refreshed = 0;

        foreach ($postIds as $postId) {
            try {
                MigrationOrchestratorFactory::refreshProductRange($postId);
                $refreshed++;
            } catch (\Throwable $exception) {
                Logger::error('Could not recompute the price range after rollback.', [
                    'fc_post_id' => $postId,
                    'error'      => $exception->getMessage(),
                ]);

                $this->log->write(
                    $migrationId,
                    Constants::ENTITY_PRODUCT,
                    $postId,
                    'error',
                    sprintf(
                        'Removed migrated variants from FluentCart product #%d but could not recompute its price range: %s. '
                        . 'Open the product and save it to correct the range.',
                        $postId,
                        $exception->getMessage(),
                    ),
                    null,
                    MigrationErrorCode::UnexpectedException,
                );
            }
        }

        if ($refreshed > 0) {
            $this->log->write(
                $migrationId,
                Constants::ENTITY_PRODUCT,
                0,
                'rollback',
                sprintf('Recomputed the price range on %d product(s) that survived the rollback.', $refreshed),
            );
        }
    }

    /**
     * Delete unmapped child rows keyed off one parent entity type.
     *
     * @param list<int> $parentIds
     * @return array<string, int> Deleted row counts, keyed by table name.
     */
    private function deleteOrphanChildrenFor(string $entityType, array $parentIds, string $migrationId): array
    {
        global $wpdb;

        if ($parentIds === []) {
            return [];
        }

        $stats = [];

        foreach (Constants::ROLLBACK_CHILD_TABLES as $spec) {
            if ($spec['parent'] !== $entityType) {
                continue;
            }

            $table = $wpdb->prefix . $spec['table'];
            $column = $spec['column'];
            $objectType = $spec['object_type'] ?? null;
            $deleted = 0;

            foreach (array_chunk($parentIds, Constants::ROLLBACK_DELETE_CHUNK) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
                $args = $chunk;

                $sql = "DELETE FROM {$table} WHERE {$column} IN ({$placeholders})";

                if ($objectType !== null) {
                    $sql .= ' AND object_type = %s';
                    $args[] = $objectType;
                }

                // Table and column come from a hardcoded constant, ids and object_type
                // are prepared. phpcs cannot see through the interpolation.
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $result = $wpdb->query($wpdb->prepare($sql, ...$args));

                if (is_int($result) && $result > 0) {
                    $deleted += $result;
                }
            }

            if ($deleted > 0) {
                $stats[$spec['table']] = $deleted;

                $this->log->write(
                    $migrationId,
                    $spec['table'],
                    0,
                    'rollback',
                    sprintf('Rolled back %d orphan row(s) from %s.', $deleted, $spec['table']),
                );
            }
        }

        return $stats;
    }

    /**
     * Delete all FluentCart records for one entity type, chunking direct table deletes.
     *
     * Products go through wp_delete_post($id, true) so WordPress removes post meta
     * and term relationships alongside the post. Categories and brands use wp_delete_term().
     * Direct FluentCart table entities are deleted in chunks of ROLLBACK_DELETE_CHUNK.
     *
     * @param array<int, object> $mappings
     */
    private function deleteEntityRecords(string $entityType, array $mappings): int
    {
        if ($entityType === Constants::ENTITY_PRODUCT) {
            foreach ($mappings as $mapping) {
                wp_delete_post((int) $mapping->fc_id, true);
            }
            return count($mappings);
        }

        if ($entityType === Constants::ENTITY_CATEGORY) {
            foreach ($mappings as $mapping) {
                wp_delete_term((int) $mapping->fc_id, 'product-categories');
            }
            return count($mappings);
        }

        if ($entityType === Constants::ENTITY_BRAND) {
            foreach ($mappings as $mapping) {
                wp_delete_term((int) $mapping->fc_id, 'product-brands');
            }
            return count($mappings);
        }

        $table = $this->resolveTable($entityType);
        if ($table === null) {
            return count($mappings);
        }

        global $wpdb;

        $ids = [];
        foreach ($mappings as $mapping) {
            $fcId = (int) $mapping->fc_id;
            if ($fcId > 0) {
                $ids[$fcId] = true;
            }
        }

        foreach (array_chunk(array_keys($ids), Constants::ROLLBACK_DELETE_CHUNK) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));

            // Table name is derived from the prefix and a hardcoded table constant.
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$table} WHERE id IN ({$placeholders})",
                ...$chunk,
            ));
        }

        return count($mappings);
    }

    /**
     * Map entity type to its FluentCart database table.
     */
    private function resolveTable(string $entityType): string|null
    {
        global $wpdb;

        return match ($entityType) {
            Constants::ENTITY_VARIATION => $wpdb->prefix . 'fct_product_variations',
            Constants::ENTITY_PRODUCT_DETAIL => $wpdb->prefix . 'fct_product_details',
            Constants::ENTITY_CUSTOMER,
            Constants::ENTITY_GUEST_CUSTOMER => $wpdb->prefix . 'fct_customers',
            Constants::ENTITY_CUSTOMER_ADDRESS => $wpdb->prefix . 'fct_customer_addresses',
            Constants::ENTITY_ORDER => $wpdb->prefix . 'fct_orders',
            Constants::ENTITY_ORDER_ITEM => $wpdb->prefix . 'fct_order_items',
            Constants::ENTITY_ORDER_ADDRESS => $wpdb->prefix . 'fct_order_addresses',
            Constants::ENTITY_ORDER_TRANSACTION => $wpdb->prefix . 'fct_order_transactions',
            Constants::ENTITY_COUPON => $wpdb->prefix . 'fct_coupons',
            Constants::ENTITY_SUBSCRIPTION => $wpdb->prefix . 'fct_subscriptions',
            Constants::ENTITY_SHIPPING_CLASS => $wpdb->prefix . 'fct_shipping_classes',
            Constants::ENTITY_ATTRIBUTE_GROUP => $wpdb->prefix . 'fct_atts_groups',
            Constants::ENTITY_ATTRIBUTE_TERM => $wpdb->prefix . 'fct_atts_terms',
            default => null,
        };
    }
}
