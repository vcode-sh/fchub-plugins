<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Storage;

use FChubPaymentPlans\Domain\Schedule\ScheduleJobRestorer;
use FChubPaymentPlans\Support\Constants;

final class Migrations
{
    public function __construct(
        private readonly \wpdb $wpdb,
        private readonly ScheduleJobRestorer $jobs,
    ) {
    }

    public function migrate(): void
    {
        if (! $this->needsMigration()) {
            return;
        }

        $this->loadDbDelta();

        foreach ($this->schemas() as $schema) {
            dbDelta($schema);
        }

        // Left unfinished, the version stays behind and the next admin request tries again.
        if (! $this->jobs->restore()) {
            return;
        }

        update_option(Constants::OPTION_DB_VERSION, Constants::DB_VERSION, true);
    }

    public function needsMigration(): bool
    {
        return version_compare((string) get_option(Constants::OPTION_DB_VERSION, '0'), Constants::DB_VERSION, '<');
    }

    public function schedulesTable(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_schedules';
    }

    public function attemptsTable(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_attempts';
    }

    public function eventsTable(): string
    {
        return $this->wpdb->prefix . 'fchub_payment_plan_events';
    }

    /**
     * @return list<string>
     */
    private function schemas(): array
    {
        $charset = $this->wpdb->get_charset_collate();

        return [
            "CREATE TABLE {$this->schedulesTable()} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                uuid VARCHAR(64) NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'pending',
                customer_id BIGINT UNSIGNED NOT NULL,
                user_id BIGINT UNSIGNED NULL,
                deposit_order_id BIGINT UNSIGNED NOT NULL,
                balance_order_id BIGINT UNSIGNED NULL,
                fluentcart_subscription_id BIGINT UNSIGNED NULL,
                native_renewal_order_id BIGINT UNSIGNED NULL,
                product_id BIGINT UNSIGNED NOT NULL,
                variation_id BIGINT UNSIGNED NOT NULL,
                plan_kind VARCHAR(40) NOT NULL DEFAULT 'deposit',
                event_start_at_gmt DATETIME NULL,
                event_end_at_gmt DATETIME NULL,
                event_timezone VARCHAR(64) NULL,
                due_rule_type VARCHAR(40) NOT NULL DEFAULT 'fixed_date',
                due_rule_value VARCHAR(100) NULL,
                late_purchase_policy VARCHAR(40) NOT NULL DEFAULT 'pay_full_now',
                capacity_policy VARCHAR(40) NOT NULL DEFAULT 'none',
                currency VARCHAR(10) NOT NULL,
                product_total BIGINT NOT NULL DEFAULT 0,
                deposit_amount BIGINT NOT NULL DEFAULT 0,
                balance_amount BIGINT NOT NULL DEFAULT 0,
                tax_amount BIGINT NOT NULL DEFAULT 0,
                shipping_amount BIGINT NOT NULL DEFAULT 0,
                fee_amount BIGINT NOT NULL DEFAULT 0,
                due_at_gmt DATETIME NOT NULL,
                due_at_local VARCHAR(32) NOT NULL,
                due_timezone VARCHAR(64) NOT NULL,
                payment_method VARCHAR(80) NULL,
                collection_mode VARCHAR(40) NOT NULL DEFAULT 'manual',
                collection_engine VARCHAR(40) NOT NULL DEFAULT 'native_payment_link',
                native_subscription_uuid VARCHAR(100) NULL,
                native_subscription_status VARCHAR(45) NULL,
                deposit_transaction_id BIGINT UNSIGNED NULL,
                balance_transaction_id BIGINT UNSIGNED NULL,
                attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
                next_retry_at_gmt DATETIME NULL,
                locked_at_gmt DATETIME NULL,
                lock_token VARCHAR(64) NULL,
                paid_at_gmt DATETIME NULL,
                canceled_at_gmt DATETIME NULL,
                expires_at_gmt DATETIME NULL,
                config LONGTEXT NULL,
                created_at_gmt DATETIME NOT NULL,
                updated_at_gmt DATETIME NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY uuid (uuid),
                UNIQUE KEY deposit_order_id (deposit_order_id),
                KEY status_due (status, due_at_gmt),
                KEY customer_status (customer_id, status),
                KEY balance_order_id (balance_order_id),
                KEY fluentcart_subscription_id (fluentcart_subscription_id),
                KEY native_renewal_order_id (native_renewal_order_id),
                KEY product_variation (product_id, variation_id),
                KEY plan_kind_due (plan_kind, due_at_gmt),
                KEY event_start (event_start_at_gmt),
                KEY user_due (user_id, due_at_gmt)
            ) {$charset};",
            "CREATE TABLE {$this->attemptsTable()} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                schedule_id BIGINT UNSIGNED NOT NULL,
                attempt_no INT UNSIGNED NOT NULL,
                mode VARCHAR(40) NOT NULL,
                status VARCHAR(40) NOT NULL DEFAULT 'pending',
                gateway VARCHAR(80) NULL,
                order_id BIGINT UNSIGNED NULL,
                transaction_id BIGINT UNSIGNED NULL,
                action_scheduler_id BIGINT UNSIGNED NULL,
                amount BIGINT NOT NULL DEFAULT 0,
                currency VARCHAR(10) NOT NULL,
                failure_code VARCHAR(100) NULL,
                failure_message TEXT NULL,
                raw_ref LONGTEXT NULL,
                started_at_gmt DATETIME NULL,
                finished_at_gmt DATETIME NULL,
                created_at_gmt DATETIME NOT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY schedule_attempt (schedule_id, attempt_no),
                KEY status_created (status, created_at_gmt),
                KEY order_id (order_id),
                KEY action_scheduler_id (action_scheduler_id)
            ) {$charset};",
            "CREATE TABLE {$this->eventsTable()} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                schedule_id BIGINT UNSIGNED NULL,
                event_type VARCHAR(80) NOT NULL,
                severity VARCHAR(20) NOT NULL DEFAULT 'info',
                actor_type VARCHAR(40) NOT NULL DEFAULT 'system',
                actor_id BIGINT UNSIGNED NULL,
                message TEXT NOT NULL,
                context LONGTEXT NULL,
                created_at_gmt DATETIME NOT NULL,
                PRIMARY KEY  (id),
                KEY schedule_created (schedule_id, created_at_gmt),
                KEY event_type (event_type)
            ) {$charset};",
        ];
    }

    private function loadDbDelta(): void
    {
        if (function_exists('dbDelta')) {
            return;
        }

        if (defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        // WordPress provides dbDelta from the upgrade file; activation smoke catches a broken load path.
    }
}
