<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Unit;

use FChubRedsys\Gateway\RedsysTransactionIndex;
use FChubRedsys\Gateway\RedsysTransactionLocator;
use FChubRedsys\Gateway\RedsysTransactionOrderResolver;
use FChubRedsys\Support\Constants;
use FChubRedsys\Tests\Support\RedsysTestCase;

final class RedsysTransactionLocatorTest extends RedsysTestCase
{
    public function testFindsTransactionViaOrderConfigFallbackAgainstOrmCollectionWithoutTypeError(): void
    {
        $order = $this->makeOrder([
            'id' => 301,
            'config' => [
                Constants::CONFIG_ORDER_REFERENCE => '2417A91C4D2F',
                Constants::CONFIG_TRANSACTION_UUID => 'trx-legacy-301',
            ],
        ]);
        $transaction = $this->makeTransaction($order, [
            'id' => 601,
            'uuid' => 'trx-current-301',
            'meta' => [],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($transaction);

        $locator = new RedsysTransactionLocator();

        self::assertSame($transaction, $locator->findByOrderReference('2417A91C4D2F'));
        self::assertSame($transaction, $locator->findByStoredTransactionUuid('trx-legacy-301'));
        self::assertNull($locator->findByOrderReference('9999ZZZZ9999'));
    }

    public function testPrefersCheckoutIndexOverFallbackScans(): void
    {
        $order = $this->makeOrder(['id' => 302]);
        $transaction = $this->makeTransaction($order, [
            'id' => 602,
            'uuid' => 'trx-indexed-302',
            'meta' => [],
        ]);
        $this->seedOrders($order);
        $this->seedTransactions($transaction);
        (new RedsysTransactionIndex())->remember('2417A91C4D30', 'trx-indexed-302');

        self::assertSame($transaction, (new RedsysTransactionLocator())->findByOrderReference('2417A91C4D30'));
    }

    public function testRejectsForeignGatewayTransactionsAndAmbiguousMultiOrderReferences(): void
    {
        $stripeOrder = $this->makeOrder(['id' => 401, 'payment_method' => 'stripe']);
        $stripeTx = $this->makeTransaction($stripeOrder, [
            'id' => 701,
            'uuid' => 'trx-stripe-401',
            'payment_method' => 'stripe',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417STRIPE01',
            ],
        ]);

        $orderA = $this->makeOrder(['id' => 402]);
        $txA = $this->makeTransaction($orderA, [
            'id' => 702,
            'uuid' => 'trx-dup-a',
            'meta' => [Constants::META_ORDER_REFERENCE => '2417COLLIDE1'],
        ]);
        $orderB = $this->makeOrder(['id' => 403]);
        $txB = $this->makeTransaction($orderB, [
            'id' => 703,
            'uuid' => 'trx-dup-b',
            'meta' => [Constants::META_ORDER_REFERENCE => '2417COLLIDE1'],
        ]);

        $this->seedOrders($stripeOrder, $orderA, $orderB);
        $this->seedTransactions($stripeTx, $txA, $txB);

        $locator = new RedsysTransactionLocator();

        self::assertNull($locator->findByCurrentTransactionUuid('trx-stripe-401'));
        self::assertNull($locator->findByOrderReference('2417STRIPE01'));
        self::assertNull($locator->findByOrderReference('2417COLLIDE1'));
    }

    public function testFindsExactMatchingTransactionOnMultiTransactionOrderCaseInsensitively(): void
    {
        $order = $this->makeOrder([
            'id' => 404,
            'config' => [
                Constants::CONFIG_ORDER_REFERENCE => '2417BAL00002',
                Constants::CONFIG_TRANSACTION_UUID => 'trx-balance-404',
            ],
        ]);
        $depositTx = $this->makeTransaction($order, [
            'id' => 704,
            'uuid' => 'trx-deposit-404',
            'vendor_charge_id' => '2417dep00001',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417dep00001',
            ],
        ]);
        $balanceTx = $this->makeTransaction($order, [
            'id' => 705,
            'uuid' => 'trx-balance-404',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417BAL00002',
            ],
        ]);

        $this->seedOrders($order);
        $this->seedTransactions($depositTx, $balanceTx);

        $locator = new RedsysTransactionLocator();

        self::assertSame($depositTx, $locator->findByOrderReference('2417DEP00001'));
        self::assertSame($balanceTx, $locator->findByOrderReference('2417bal00002'));
    }

    public function testTransactionIndexCapsEntriesPrunesExpiredAndReadsLegacyPerKeyOptions(): void
    {
        $index = new RedsysTransactionIndex(maxEntries: 3, ttlSeconds: 60);
        $index->remember('2417CAP00001', 'trx-cap-1');
        $index->remember('2417CAP00002', 'trx-cap-2');
        $index->remember('2417CAP00003', 'trx-cap-3');
        $index->remember('2417CAP00004', 'trx-cap-4');

        // Oldest entry was evicted once cap (3) was exceeded.
        self::assertSame('', $index->findTransactionUuid('2417CAP00001'));
        self::assertSame('trx-cap-2', $index->findTransactionUuid('2417cap00002'));
        self::assertSame('trx-cap-4', $index->findTransactionUuid('2417CAP00004'));

        // Expired entries are ignored on read and pruned on next write.
        $stored = get_option('fchub_redsys_transaction_index', []);
        $stored['2417CAP00002']['indexed_at'] = time() - 120;
        update_option('fchub_redsys_transaction_index', $stored, false);
        self::assertSame('', $index->findTransactionUuid('2417CAP00002'));

        // Legacy per-reference option fallback still resolves cleanly.
        $legacyRef = '2417LEG00001';
        update_option('fchub_redsys_transaction_index_' . hash('sha256', $legacyRef), [
            'order_reference' => $legacyRef,
            'transaction_uuid' => 'trx-legacy-opt',
            'indexed_at' => time(),
        ], false);
        self::assertSame('trx-legacy-opt', $index->findTransactionUuid('2417leg00001'));

        // All-numeric Ds_Order values (cast to int array keys by PHP) must survive read/write cycles.
        $index->remember('241712345678', 'trx-numeric-ref');
        self::assertSame('trx-numeric-ref', $index->findTransactionUuid('241712345678'));
    }

    public function testLocatorExcludesRefundTransactionsAndOrderResolverMatchesOrderReferenceCaseInsensitively(): void
    {
        $order = $this->makeOrder([
            'id' => 405,
            'config' => [
                Constants::CONFIG_ORDER_REFERENCE => '2417CHG00405',
            ],
        ]);
        $chargeTx = $this->makeTransaction($order, [
            'id' => 706,
            'uuid' => 'trx-charge-405',
            'transaction_type' => 'charge',
            'status' => 'succeeded',
            'vendor_charge_id' => '2417CHG00405',
            'meta' => [
                Constants::META_ORDER_REFERENCE => '2417CHG00405',
            ],
        ]);
        $refundTx = $this->makeTransaction($order, [
            'id' => 707,
            'uuid' => 'trx-refund-405',
            'transaction_type' => 'refund',
            'status' => 'refunded',
            'total' => 500,
            'vendor_charge_id' => '2417CHG00405',
            'meta' => [
                'parent_id' => 706,
            ],
        ]);

        $this->seedOrders($order);
        $this->seedTransactions($chargeTx, $refundTx);

        $locator = new RedsysTransactionLocator();

        self::assertSame($chargeTx, $locator->findByOrderReference('2417chg00405'));
        self::assertSame($chargeTx, $locator->findLatestTransactionForOrder($order));
        self::assertSame(
            $order,
            (new RedsysTransactionOrderResolver())->findByTrackedConfig(Constants::CONFIG_ORDER_REFERENCE, '2417chg00405')
        );
    }
}
