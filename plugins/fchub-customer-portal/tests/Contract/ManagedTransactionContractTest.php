<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

use FluentCart\App\Models\Subscription;
use PHPUnit\Framework\TestCase;

/** Proves nested Core config writes cannot commit the synthetic outer fixture. */
final class ManagedTransactionContractTest extends TestCase
{
    public function testNestedConfigCommitLeavesOuterTransactionOwnedByFixture(): void
    {
        global $wpdb;
        $fixture = new ContractFixture(managedTransaction: true);
        $connection = (new Subscription())->getConnection();
        $failure = null;
        try {
            $subscription = Subscription::query()->where('uuid', $fixture->subscriptionUuid)->firstOrFail();
            $subscription->mergeConfig(['contract_savepoint' => 'synthetic']);
            self::assertSame(1, $connection->transactionLevel());
            self::assertSame('1', (string) $wpdb->get_var('SELECT @@in_transaction'));
            self::assertSame('synthetic', $subscription->fresh()->config['contract_savepoint']);
        } catch (\Throwable $error) {
            $failure = $error;
        } finally {
            $fixture->cleanup();
        }
        self::assertSame(0, $connection->transactionLevel());
        self::assertSame('0', (string) $wpdb->get_var('SELECT @@in_transaction'));
        self::assertNull(Subscription::query()->where('uuid', $fixture->subscriptionUuid)->first());
        if ($failure !== null) {
            throw $failure;
        }
    }
}
