<?php

declare(strict_types=1);

namespace FChubPaymentPlans\FluentCart;

use FluentCart\App\Models\Customer;
use FluentCart\App\Models\Order;
use FluentCart\App\Models\Subscription;

/**
 * Safely writes payment plan lifecycle entries into FluentCart's native
 * Order, Subscription, and Customer activity timelines.
 */
final class OrderActivityLogger
{
    public function logOrder(
        int|object $order,
        string $title,
        string $description = '',
        string $type = 'info',
        string $by = '',
    ): bool {
        $target = is_int($order) ? $this->findOrder($order) : $order;

        return $this->writeLog($target, $title, $description, $type, $by);
    }

    public function logSubscription(
        int|object $subscription,
        string $title,
        string $description = '',
        string $type = 'info',
        string $by = '',
    ): bool {
        $target = is_int($subscription) ? $this->findSubscription($subscription) : $subscription;

        return $this->writeLog($target, $title, $description, $type, $by);
    }

    public function logCustomer(
        int|object $customer,
        string $title,
        string $description = '',
        string $type = 'info',
        string $by = '',
    ): bool {
        $target = is_int($customer) ? $this->findCustomer($customer) : $customer;

        return $this->writeLog($target, $title, $description, $type, $by);
    }

    private function writeLog(
        ?object $target,
        string $title,
        string $description,
        string $type,
        string $by,
    ): bool {
        if ($target === null || trim($title) === '' || ! method_exists($target, 'addLog')) {
            return false;
        }

        try {
            $target->addLog($title, $description, $type, $by);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private function findOrder(int $orderId): ?object
    {
        if ($orderId <= 0 || ! class_exists(Order::class)) {
            return null;
        }

        try {
            $order = Order::find($orderId);

            return is_object($order) ? $order : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function findSubscription(int $subscriptionId): ?object
    {
        if ($subscriptionId <= 0 || ! class_exists(Subscription::class)) {
            return null;
        }

        try {
            $subscription = Subscription::find($subscriptionId);

            return is_object($subscription) ? $subscription : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function findCustomer(int $customerId): ?object
    {
        if ($customerId <= 0 || ! class_exists(Customer::class)) {
            return null;
        }

        try {
            $query = Customer::query();
            $finder = [$query, 'find'];
            $customer = is_callable($finder) ? $finder($customerId) : null;

            return is_object($customer) ? $customer : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
