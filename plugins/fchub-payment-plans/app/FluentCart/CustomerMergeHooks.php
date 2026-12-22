<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FChubPaymentPlans\Storage\ScheduleRepository;

/**
 * Registers the schedules table for FluentCart's transactional customer merge
 * check and atomically re-assigns schedules when FluentCart merges customers.
 */
final readonly class CustomerMergeHooks
{
    public function __construct(
        private \wpdb $wpdb,
        private ScheduleRepository $schedules,
    ) {
    }

    public function register(): void
    {
        add_filter('fluent_cart/customer/recovery_transaction_tables', [$this, 'registerTransactionTable'], 20, 1);
        add_action('fluent_cart/customer_resources_moved', [$this, 'moveCustomerSchedules'], 20, 1);
    }

    /**
     * CustomerMerger::supportsTransactions() expects full prefixed table names.
     *
     * @param array<int, string> $tables
     * @return array<int, string>
     */
    public function registerTransactionTable(array $tables): array
    {
        $table = $this->schedules->table();
        if (! in_array($table, $tables, true)) {
            $tables[] = $table;
        }

        return $tables;
    }

    public function moveCustomerSchedules(mixed $data): void
    {
        if (! is_array($data)) {
            return;
        }

        $fromCustomerId = is_numeric($data['from_customer_id'] ?? null) ? (int) $data['from_customer_id'] : 0;
        $toCustomerId = is_numeric($data['to_customer_id'] ?? null) ? (int) $data['to_customer_id'] : 0;

        if ($fromCustomerId <= 0 || $toCustomerId <= 0 || $fromCustomerId === $toCustomerId) {
            return;
        }

        $toUserId = $this->resolveTargetUserId($toCustomerId, $data);
        $table = $this->schedules->table();
        $now = gmdate('Y-m-d H:i:s');

        if ($toUserId !== null && $toUserId > 0) {
            $this->wpdb->query($this->wpdb->prepare(
                "UPDATE {$table} SET `customer_id` = %d, `user_id` = %d, `updated_at_gmt` = %s WHERE `customer_id` = %d",
                $toCustomerId,
                $toUserId,
                $now,
                $fromCustomerId,
            ));

            return;
        }

        $this->wpdb->query($this->wpdb->prepare(
            "UPDATE {$table} SET `customer_id` = %d, `user_id` = NULL, `updated_at_gmt` = %s WHERE `customer_id` = %d",
            $toCustomerId,
            $now,
            $fromCustomerId,
        ));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveTargetUserId(int $toCustomerId, array $data): ?int
    {
        if (is_numeric($data['to_user_id'] ?? null) && (int) $data['to_user_id'] > 0) {
            return (int) $data['to_user_id'];
        }

        $target = $data['to_customer'] ?? null;
        if (is_object($target) && isset($target->user_id) && is_numeric($target->user_id) && (int) $target->user_id > 0) {
            return (int) $target->user_id;
        }
        if (is_array($target) && is_numeric($target['user_id'] ?? null) && (int) $target['user_id'] > 0) {
            return (int) $target['user_id'];
        }

        if (class_exists('\\FluentCart\\App\\Models\\Customer')) {
            $query = \FluentCart\App\Models\Customer::query();
            if (method_exists($query, 'find')) {
                $customer = $query->find($toCustomerId);
                if (is_object($customer) && property_exists($customer, 'user_id')) {
                    return is_numeric($customer->user_id) && (int) $customer->user_id > 0
                        ? (int) $customer->user_id
                        : null;
                }
            }
        }

        $customersTable = $this->wpdb->prefix . 'fct_customers';
        $userId = $this->wpdb->get_var($this->wpdb->prepare(
            "SELECT user_id FROM {$customersTable} WHERE id = %d LIMIT 1",
            $toCustomerId,
        ));

        return is_numeric($userId) && (int) $userId > 0 ? (int) $userId : null;
    }
}
