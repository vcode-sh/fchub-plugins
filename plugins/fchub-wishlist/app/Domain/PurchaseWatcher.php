<?php

declare(strict_types=1);

namespace FChubWishlist\Domain;

use FChubWishlist\Domain\Actions\AutoRemovePurchasedAction;
use FChubWishlist\Storage\WishlistItemRepository;
use FChubWishlist\Storage\WishlistRepository;
use FChubWishlist\Support\Hooks;
use FChubWishlist\Support\Logger;

defined('ABSPATH') || exit;

class PurchaseWatcher
{
    /**
     * Register the order_paid_done hook listener.
     */
    public static function register(): void
    {
        add_action('fluent_cart/order_paid_done', [self::class, 'onOrderPaid'], 20, 1);
    }

    /**
     * Handle order paid event: auto-remove purchased items from wishlist.
     *
     * @param array{order: object, transaction: object, customer: object} $data
     */
    public static function onOrderPaid(array $data): void
    {
        // Check if auto-remove is enabled
        $enabled = apply_filters(
            'fchub_wishlist/auto_remove_purchased',
            Hooks::getSetting('auto_remove_purchased', 'yes') === 'yes'
        );

        if (!$enabled) {
            return;
        }

        $order = $data['order'] ?? null;

        if (!is_object($order)) {
            return;
        }

        $userId = self::resolveUserId($order, $data);

        if ($userId <= 0) {
            return;
        }

        // Extract product+variant pairs from order items
        $purchasedItems = self::extractOrderItems($order);

        if (empty($purchasedItems)) {
            return;
        }

        $action = new AutoRemovePurchasedAction(
            new WishlistItemRepository(),
            new WishlistRepository()
        );

        $removed = $action->execute($userId, $purchasedItems, (int) $order->id);

        if ($removed > 0) {
            Logger::debug('PurchaseWatcher removed items after order', [
                'order_id' => $order->id,
                'user_id'  => $userId,
                'removed'  => $removed,
            ]);
        }
    }

    /**
     * Resolve the WordPress user ID from a FluentCart order event payload.
     *
     * FluentCart orders do not carry a user_id column; the WP user lives on the
     * customer relation ($order->customer->user_id or $data['customer']->user_id),
     * with a fallback lookup via customer_id when the relation is not hydrated.
     *
     * @param array<string, mixed> $data
     */
    private static function resolveUserId(object $order, array $data): int
    {
        $userId = (int) ($order->user_id ?? 0);
        if ($userId > 0) {
            return $userId;
        }

        $orderCustomer = $order->customer ?? null;
        if (is_object($orderCustomer) && (int) ($orderCustomer->user_id ?? 0) > 0) {
            return (int) $orderCustomer->user_id;
        }

        $eventCustomer = $data['customer'] ?? null;
        if (is_object($eventCustomer) && (int) ($eventCustomer->user_id ?? 0) > 0) {
            return (int) $eventCustomer->user_id;
        }

        // Skip DB fallback when an attached customer explicitly reports guest (user_id = 0).
        if (
            (is_object($orderCustomer) && isset($orderCustomer->user_id))
            || (is_object($eventCustomer) && isset($eventCustomer->user_id))
        ) {
            return 0;
        }

        $customerId = (int) ($order->customer_id ?? (is_object($eventCustomer) ? ($eventCustomer->id ?? 0) : 0));
        if ($customerId <= 0) {
            return 0;
        }

        global $wpdb;
        $customersTable = $wpdb->prefix . 'fct_customers';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fallback customer lookup when FluentCart order payload omits the customer relation.
        $lookedUp = $wpdb->get_var($wpdb->prepare(
            'SELECT user_id FROM %i WHERE id = %d LIMIT 1',
            $customersTable,
            $customerId
        ));

        return (int) $lookedUp;
    }

    /**
     * Extract product_id and variant_id from order items.
     *
     * @return array<int, array{product_id: int, variant_id: int}>
     */
    private static function extractOrderItems(object $order): array
    {
        $items = [];

        // FluentCart order items: post_id = product ID, object_id = variant ID
        $orderItems = $order->order_items ?? [];

        if (is_object($orderItems) && method_exists($orderItems, 'all')) {
            $orderItems = $orderItems->all();
        }

        foreach ($orderItems as $orderItem) {
            $productId = (int) ($orderItem->post_id ?? $orderItem->product_id ?? 0);
            $variantId = (int) ($orderItem->object_id ?? $orderItem->variant_id ?? 0);

            if ($productId > 0) {
                $items[] = [
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                ];
            }
        }

        return $items;
    }
}
