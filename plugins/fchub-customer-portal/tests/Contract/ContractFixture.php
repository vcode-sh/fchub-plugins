<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FluentCart\Api\Resource\CustomerResource;
use FluentCart\App\Models\Customer;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** Owns only synthetic rows, inserted without model or WordPress lifecycle events. */
final class ContractFixture
{
    public int $userId;
    public int $foreignUserId = 0;
    public string $orderUuid;
    public string $subscriptionUuid;
    public string $foreignOrderUuid;
    public string $foreignSubscriptionUuid;
    public string $licenseKey = '';
    public string $customerName = 'Contract';
    public string $productTitle = 'Contract Download';
    private bool $active = false;
    private mixed $managedConnection = null;
    /** @var array<string, list<int>> */
    private array $rows = [];

    public function __construct(bool $hostile = false, bool $temporaryLicenses = false, bool $managedTransaction = false)
    {
        global $wpdb;
        if ($hostile) {
            $this->productTitle = 'Contract <img src=x onerror=alert(1)> Download';
            $this->customerName = 'Contract <svg onload=alert(2)>';
        }
        $tables = ['users', 'usermeta', 'posts', 'fct_customers', 'fct_orders', 'fct_order_items',
            'fct_order_transactions', 'fct_subscriptions', 'fct_subscription_meta', 'fct_product_variations',
            'fct_product_downloads', 'fct_customer_addresses', 'fct_order_addresses'];
        if ($managedTransaction) {
            $tables[] = 'fct_activity';
        }
        if (\FluentCart\Api\ModuleSettings::isActive('license') && \FluentCart\App\App::isProActive()) {
            $tables[] = 'fct_licenses';
        }
        foreach ($tables as $table) {
            $engine = $wpdb->get_var($wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
                $wpdb->prefix . $table
            ));
            if ($temporaryLicenses && $table === 'fct_licenses' && $engine === null) {
                $definition = $wpdb->get_row('SHOW CREATE TABLE `' . $wpdb->prefix . $table . '`', ARRAY_N);
                Assert::assertStringContainsString('ENGINE=InnoDB', $definition[1]);
                $engine = 'InnoDB';
            }
            Assert::assertSame('InnoDB', $engine, 'Fixture rollback requires InnoDB: ' . $table);
        }
        $connection = (new Customer())->getConnection();
        $property = new \ReflectionProperty($connection, 'wpdb');
        Assert::assertSame($wpdb, $property->getValue($connection), 'The real ORM must share the transaction connection.');
        Assert::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        if ($managedTransaction) {
            foreach ([new \FluentCart\App\Models\Subscription(), new \FluentCart\App\Models\CustomerAddresses(),
                new \FluentCart\App\Models\Order(), new \FluentCart\App\Models\OrderTransaction(), new \FluentCart\App\Models\Activity()] as $model) {
                Assert::assertSame($connection, $model->getConnection(), 'Mutation models must share the same ORM connection instance.');
            }
            Assert::assertSame(0, $connection->transactionLevel());
            $connection->beginTransaction();
            $this->managedConnection = $connection;
            Assert::assertSame(1, $connection->transactionLevel());
        } else {
            Assert::assertNotFalse($wpdb->query('START TRANSACTION'));
        }
        $this->active = true;
        register_shutdown_function($this->cleanup(...));
        try {
            $this->populate();
        } catch (\Throwable $error) {
            $this->cleanup();
            throw $error;
        }
    }

    private function populate(): void
    {
        $token = 'fchub-cp-contract-' . bin2hex(random_bytes(6));
        $date = '2026-11-01 12:00:00';
        $email = $token . '@example.invalid';
        $this->userId = $this->insert('users', ['user_login' => $token, 'user_pass' => '*', 'user_nicename' => $token,
            'user_email' => $email, 'user_registered' => $date, 'display_name' => 'Contract Customer']);
        $customer = $this->insert('fct_customers', ['user_id' => $this->userId, 'email' => $email,
            'first_name' => $this->customerName, 'last_name' => 'Customer', 'notes' => '', 'uuid' => $token,
            'created_at' => $date, 'updated_at' => $date]);
        Assert::assertNotNull(Customer::query()->find($customer), 'Real ORM must see the uncommitted fixture.');
        $product = $this->insert('posts', ['post_author' => $this->userId, 'post_date' => $date, 'post_date_gmt' => $date,
            'post_title' => $this->productTitle, 'post_content' => '', 'post_excerpt' => '', 'post_status' => 'publish',
            'post_name' => $token, 'post_type' => 'fluent-products', 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '']);
        $variant = $this->insert('fct_product_variations', ['post_id' => $product, 'variation_title' => 'Annual',
            'payment_type' => 'subscription', 'fulfillment_type' => 'digital', 'item_price' => 1200,
            'other_info' => '{"subscription_info":{"billing_interval":"yearly"}}']);
        $this->orderUuid = $token . '-order';
        $order = $this->insert('fct_orders', ['customer_id' => $customer, 'uuid' => $this->orderUuid,
            'invoice_no' => 'CONTRACT-1', 'status' => 'completed', 'type' => 'subscription', 'mode' => 'test',
            'payment_method' => 'offline_payment', 'payment_method_title' => 'Offline payment', 'payment_status' => 'paid',
            'currency' => 'USD', 'fulfillment_type' => 'digital', 'subtotal' => 1200, 'total_amount' => 1200,
            'total_paid' => 1200, 'created_at' => $date, 'updated_at' => $date]);
        $this->insert('fct_order_items', ['order_id' => $order, 'post_id' => $product, 'object_id' => $variant,
            'post_title' => $this->productTitle, 'title' => 'Annual', 'quantity' => 1, 'unit_price' => 1200,
            'subtotal' => 1200, 'line_total' => 1200, 'payment_type' => 'subscription', 'fulfillment_type' => 'digital',
            'created_at' => $date, 'updated_at' => $date]);
        if (\FluentCart\Api\ModuleSettings::isActive('license') && \FluentCart\App\App::isProActive()) {
            $this->licenseKey = $token . '-license';
            foreach ([[$this->licenseKey, null, 0, 0], [$token . '-finite', '2035-01-01 00:00:00', 3, 2]] as [$key, $expiry, $limit, $count]) {
                $this->insert('fct_licenses', ['status' => 'active', 'limit' => $limit, 'activation_count' => $count,
                    'license_key' => $key, 'product_id' => $product, 'variation_id' => $variant, 'order_id' => $order,
                    'parent_id' => null, 'customer_id' => $customer, 'expiration_date' => $expiry,
                    'last_reminder_sent' => null, 'last_reminder_type' => null, 'subscription_id' => 0,
                    'config' => '{}', 'created_at' => $date, 'updated_at' => $date]);
            }
        }
        $this->subscriptionUuid = $token . '-subscription';
        $subscription = $this->insert('fct_subscriptions', ['customer_id' => $customer, 'parent_order_id' => $order,
            'uuid' => $this->subscriptionUuid, 'product_id' => $product, 'variation_id' => $variant,
            'item_name' => 'Contract Download', 'currency' => 'USD', 'billing_interval' => 'yearly',
            'recurring_amount' => 1200, 'recurring_total' => 1200, 'bill_count' => 1, 'bill_times' => 3,
            'vendor_subscription_id' => '', 'collection_method' => 'manual', 'status' => 'active', 'current_payment_method' => 'offline_payment',
            'next_billing_date' => '2030-11-01 12:00:00', 'created_at' => $date, 'updated_at' => $date]);
        if ($this->managedConnection === null) {
            $this->insert('fct_subscription_meta', ['subscription_id' => $subscription, 'meta_key' => 'active_payment_method',
            'meta_value' => '{"brand":"visa","last_four":"0042","method":"offline_payment"}']);
        }
        $this->insert('fct_order_transactions', ['order_id' => $order, 'subscription_id' => $subscription,
            'uuid' => $token . '-transaction', 'status' => 'succeeded', 'payment_method' => 'offline_payment',
            'payment_mode' => 'test', 'currency' => 'USD', 'total' => 1200, 'created_at' => $date, 'updated_at' => $date]);
        $this->insert('fct_product_downloads', ['post_id' => $product, 'product_variation_id' => '[]',
            'download_identifier' => $token, 'title' => 'Contract file', 'file_name' => 'contract.txt',
            'file_path' => 'contract-not-a-real-file.txt', 'file_size' => '128', 'driver' => 'local']);
        if ($this->managedConnection !== null) {
            $this->foreignUserId = $this->insert('users', ['user_login' => $token . '-foreign', 'user_pass' => '*',
                'user_nicename' => $token . '-foreign', 'user_email' => 'foreign-' . $email,
                'user_registered' => $date, 'display_name' => 'Foreign Synthetic']);
        }
        $foreignCustomer = $this->insert('fct_customers', ['user_id' => $this->foreignUserId, 'email' => 'foreign-' . $email,
            'notes' => '', 'uuid' => $token . '-foreign']);
        $this->foreignOrderUuid = $token . '-foreign-order';
        $foreignOrder = $this->insert('fct_orders', ['customer_id' => $foreignCustomer,
            'uuid' => $this->foreignOrderUuid, 'payment_method' => 'offline_payment',
            'payment_method_title' => 'Offline payment', 'currency' => 'USD', 'created_at' => $date]);
        $this->foreignSubscriptionUuid = $token . '-foreign-subscription';
        $this->insert('fct_subscriptions', ['customer_id' => $foreignCustomer, 'parent_order_id' => $foreignOrder,
            'uuid' => $this->foreignSubscriptionUuid, 'product_id' => $product, 'variation_id' => $variant,
            'item_name' => 'Foreign contract subscription', 'status' => 'active']);
        foreach (['billing', 'shipping'] as $type) {
            $address = ['type' => $type, 'name' => 'Contract Customer', 'address_1' => '1 Contract Street',
                'address_2' => 'Suite 2', 'city' => 'London', 'state' => 'LND', 'country' => 'GB', 'postcode' => 'SW1A 1AA'];
            $this->insert('fct_customer_addresses', $address + ['customer_id' => $customer, 'is_primary' => 1,
                'label' => 'Contract', 'email' => $email, 'phone' => '+442000000000',
                'meta' => '{"company_name":"Contract Ltd","vat_number":"GB123456789"}']);
            $this->insert('fct_order_addresses', $address + ['order_id' => $order]);
        }
    }

    /** @param array<string, int|string|null> $data */
    private function insert(string $table, array $data): int
    {
        global $wpdb;
        if ($wpdb->insert($wpdb->prefix . $table, $data) === false) {
            throw new RuntimeException('Contract fixture insert failed for ' . $table . ': ' . $wpdb->last_error);
        }
        $id = (int) $wpdb->insert_id;
        $this->rows[$table][] = $id;
        return $id;
    }

    /** Creates an unpaid invoice belonging only to this synthetic parent. */
    public function pendingRenewal(): int
    {
        global $wpdb;
        $parent = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}fct_orders WHERE uuid = %s", $this->orderUuid), ARRAY_A);
        $subscription = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}fct_subscriptions WHERE uuid = %s", $this->subscriptionUuid));
        $order = $this->insert('fct_orders', ['parent_id' => (int) $parent['id'], 'customer_id' => (int) $parent['customer_id'],
            'uuid' => $this->orderUuid . '-pending', 'type' => 'renewal', 'status' => 'pending', 'payment_status' => 'pending',
            'currency' => 'USD', 'payment_method' => 'offline_payment', 'total_amount' => 1200]);
        $this->insert('fct_order_transactions', ['order_id' => $order, 'subscription_id' => (int) $subscription,
            'uuid' => $this->orderUuid . '-pending-transaction', 'status' => 'pending', 'payment_method' => 'offline_payment',
            'payment_mode' => 'test', 'currency' => 'USD', 'total' => 1200]);
        return $order;
    }

    public function markEmailUnverified(): void
    {
        $this->insert('usermeta', ['user_id' => $this->userId,
            'meta_key' => \FluentCart\App\Services\CustomerIdentity\EmailVerificationService::UNVERIFIED_META_KEY,
            'meta_value' => maybe_serialize(['email' => get_userdata($this->userId)->user_email, 'verified' => false])]);
        wp_cache_delete($this->userId, 'user_meta');
    }

    public function cleanup(): void
    {
        if (!$this->active) {
            return;
        }
        global $wpdb;
        CustomerResource::resetCurrentCustomerRuntimeCache();
        wp_set_current_user(0);
        if ($this->managedConnection !== null) {
            foreach ($this->rows['users'] ?? [] as $userId) {
                $this->rows['usermeta'] = array_merge($this->rows['usermeta'] ?? [], array_map('intval',
                    $wpdb->get_col($wpdb->prepare("SELECT umeta_id FROM {$wpdb->usermeta} WHERE user_id = %d", $userId))));
            }
            foreach ($this->rows['fct_customers'] ?? [] as $customerId) {
                $this->rows['fct_customer_addresses'] = array_merge($this->rows['fct_customer_addresses'] ?? [], array_map('intval',
                    $wpdb->get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}fct_customer_addresses WHERE customer_id = %d", $customerId))));
            }
            $this->rows['fct_activity'] = array_map('intval', $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}fct_activity WHERE user_id = %d", $this->userId)));
        }
        $wasInTransaction = (string) $wpdb->get_var('SELECT @@in_transaction');
        if ($this->managedConnection !== null) {
            $this->managedConnection->rollBack(0);
            $rolledBack = $wpdb->query('ROLLBACK');
        } else {
            $rolledBack = $wpdb->query('ROLLBACK');
        }
        $this->active = false;
        foreach ($this->rows['users'] ?? [] as $userId) {
            clean_user_cache($userId);
            wp_cache_delete($userId, 'user_meta');
        }
        foreach ($this->rows['posts'] ?? [] as $postId) {
            wp_cache_delete($postId, 'posts');
            wp_cache_delete($postId, 'post_meta');
        }
        CustomerResource::resetCurrentCustomerRuntimeCache();
        if ($this->managedConnection !== null) {
            Assert::assertSame(0, $this->managedConnection->transactionLevel());
            Assert::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        }
        Assert::assertSame('1', $wasInTransaction, 'Fixture transaction must remain open.');
        Assert::assertNotFalse($rolledBack);
        foreach ($this->rows as $table => $ids) {
            foreach ($ids as $id) {
                Assert::assertSame('0', (string) $wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->prefix}{$table} WHERE " . ($table === 'usermeta' ? 'umeta_id' : 'ID') . " = %d", $id
                )), 'Fixture record survived rollback: ' . $table);
            }
        }
    }
}
