<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Unit;

use FChubRedsys\Gateway\RedsysBrowserReturnController;
use FChubRedsys\Gateway\RedsysReceiptRedirectController;
use FChubRedsys\Gateway\RedsysRefundAttemptLedger;
use FChubRedsys\Gateway\RedsysRefundAttemptLock;
use FChubRedsys\Gateway\RedsysRefundContext;
use FChubRedsys\Gateway\RedsysSignedResponseAttemptLock;
use FChubRedsys\Gateway\RedsysSubscriptions;
use FChubRedsys\Gateway\RedsysTransactionIndex;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLedger;
use FChubRedsys\Subscription\RedsysMitRenewalAttemptLock;
use FChubRedsys\Subscription\RedsysMitRenewalContext;
use FChubRedsys\Subscription\RedsysStoredCredential;
use FChubRedsys\Support\Constants;
use FChubRedsys\Support\RedsysAdvisoryLock;
use FChubRedsys\Support\RedsysOptionMaintenance;
use FChubRedsys\Tests\Support\RedsysTestCase;
use FluentCart\App\Models\Subscription;

final class RedsysConcurrencyAndMaintenanceTest extends RedsysTestCase
{
    public function testLocksUseMysqlAdvisoryLocksWhenWpdbIsAvailable(): void
    {
        $fakeWpdb = new class {
            /** @var array<string, bool> */
            public array $locks = [];

            /** @var list<string> */
            public array $queries = [];

            public function prepare(string $query, int|string ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), $args);
            }

            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Mirrors wpdb::get_var().
            public function get_var(string $sql): ?string
            {
                $this->queries[] = $sql;

                if (preg_match("/GET_LOCK\('([^']+)',\s*\d+\)/", $sql, $matches) === 1) {
                    $name = $matches[1];
                    if (strlen($name) > 64) {
                        throw new \RuntimeException('MySQL lock name exceeded 64 chars: ' . $name);
                    }
                    if (!empty($this->locks[$name])) {
                        return '0';
                    }
                    $this->locks[$name] = true;

                    return '1';
                }

                if (preg_match("/RELEASE_LOCK\('([^']+)'\)/", $sql, $matches) === 1) {
                    unset($this->locks[$matches[1]]);

                    return '1';
                }

                if (preg_match("/IS_FREE_LOCK\('([^']+)'\)/", $sql, $matches) === 1) {
                    return empty($this->locks[$matches[1]]) ? '1' : '0';
                }

                return null;
            }
        };

        $GLOBALS['wpdb'] = $fakeWpdb;

        $order = $this->makeOrder(['id' => 901]);
        $tx = $this->makeTransaction($order, ['id' => 902, 'uuid' => 'trx-lock-902']);

        $signedLockA = new RedsysSignedResponseAttemptLock();
        $signedLockB = new RedsysSignedResponseAttemptLock();
        self::assertTrue($signedLockA->acquire($tx));
        self::assertFalse($signedLockB->acquire($tx));
        self::assertTrue($signedLockB->isLocked($tx));
        $signedLockB->release($tx); // Non-owner must not release.
        self::assertTrue($signedLockA->isLocked($tx));
        $signedLockA->release($tx);
        self::assertFalse($signedLockA->isLocked($tx));

        $refundLockA = new RedsysRefundAttemptLock();
        $refundLockB = new RedsysRefundAttemptLock();
        self::assertTrue($refundLockA->acquire($tx));
        self::assertFalse($refundLockB->acquire($tx));
        $refundLockA->release($tx);
        self::assertTrue($refundLockB->acquire($tx));
        $refundLockB->release($tx);

        $mitLockA = new RedsysMitRenewalAttemptLock();
        $mitLockB = new RedsysMitRenewalAttemptLock();
        self::assertTrue($mitLockA->acquire(901, 1));
        self::assertFalse($mitLockB->acquire(901, 1));
        $mitLockA->release(901, 1);
        self::assertFalse($mitLockB->isLocked(901, 1));

        self::assertNotEmpty($fakeWpdb->queries);
    }

    public function testScheduledRenewalSyncChunksBeyondFiftySubscriptionsAndSkipsSystemManual(): void
    {
        $settings = $this->makeSettings(['enable_recurring' => 'yes']);
        $subscriptions = [];
        $keyFingerprint = hash('sha256', $settings->getSignatureKeyForMode('test'));
        $nextBilling = gmdate('Y-m-d H:i:s', time() + 86400);

        for ($i = 1; $i <= 55; $i++) {
            $order = $this->makeOrder(['id' => 1000 + $i, 'mode' => 'test', 'currency' => 'EUR']);
            $sub = new Subscription([
                'id' => $i,
                'status' => 'active',
                'current_payment_method' => Constants::GATEWAY_SLUG,
                'collection_method' => $i === 10 ? 'system' : ($i === 11 ? 'manual' : 'automatic'),
                'vendor_subscription_id' => 'sub-' . $i,
                'recurring_total' => 1500,
                'currency' => 'EUR',
                'next_billing_date' => $nextBilling,
                'order' => $order,
            ]);
            $credential = new RedsysStoredCredential('tok-' . $i, 'cof-' . $i, '1229');
            $sub->updateMeta(Constants::META_STORED_CREDENTIAL, $credential->toArrayForBinding([
                'scope' => 'subscription',
                'subscription_id' => (string) $i,
                'subscription_reference' => 'sub-' . $i,
                'mode' => 'test',
                'merchant_code' => '999008881',
                'terminal' => '1',
                'signature_key_fingerprint' => $keyFingerprint,
            ]));
            $subscriptions[] = $sub;
        }

        Subscription::seedRecords($subscriptions);

        (new RedsysSubscriptions($settings))->handleScheduledRenewalSync();

        $scheduledIds = array_map(
            static fn (array $action): string => (string) ($action['args']['subscription_id'] ?? ''),
            $GLOBALS['_fchub_redsys_test_scheduled_actions']
        );

        self::assertCount(53, $scheduledIds);
        self::assertContains('55', $scheduledIds);
        self::assertNotContains('10', $scheduledIds);
        self::assertNotContains('11', $scheduledIds);
    }

    public function testOptionMaintenancePrunesOldTerminalRowsAndPreservesRecentOrLockRows(): void
    {
        $oldTimestamp = time() - (100 * 86400);
        $recentTimestamp = time() - (10 * 86400);

        $rows = [
            'fchub_redsys_refund_attempt_old' => ['status' => 'success', 'completed_at' => $oldTimestamp],
            'fchub_redsys_refund_attempt_recent' => ['status' => 'success', 'completed_at' => $recentTimestamp],
            'fchub_redsys_refund_attempt_lock_old' => ['acquired_at' => $oldTimestamp, 'expires_at' => $oldTimestamp],
            'fchub_redsys_mit_attempt_old' => ['status' => 'rejected', 'completed_at' => $oldTimestamp],
            'fchub_redsys_mit_attempt_submitted' => ['status' => 'submitted', 'reserved_at' => $oldTimestamp],
            'fchub_redsys_subscription_renewal_context_processed_old' => ['processed_at' => $oldTimestamp],
            'fchub_redsys_subscription_renewal_context_processed_recent' => ['processed_at' => $recentTimestamp],
        ];

        foreach ($rows as $name => $value) {
            update_option($name, $value, false);
        }

        $GLOBALS['wpdb'] = new class ($rows) {
            public string $options = 'wp_options';

            /** @param array<string, mixed> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Mirrors wpdb::esc_like().
            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function prepare(string $query, int|string ...$args): string
            {
                unset($args);

                return $query;
            }

            /** @return list<array{option_name: string, option_value: string}> */
            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Mirrors wpdb::get_results().
            public function get_results(string $sql, string $output = 'ARRAY_A'): array
            {
                unset($sql, $output);
                $result = [];
                foreach ($this->rows as $name => $value) {
                    $result[] = [
                        'option_name' => $name,
                        'option_value' => serialize($value),
                    ];
                }

                return $result;
            }
        };

        $deleted = (new RedsysOptionMaintenance())->pruneExpiredOptions();

        self::assertSame(3, $deleted);
        self::assertNull(get_option('fchub_redsys_refund_attempt_old', null));
        self::assertNull(get_option('fchub_redsys_mit_attempt_old', null));
        self::assertNull(get_option('fchub_redsys_subscription_renewal_context_processed_old', null));
        self::assertIsArray(get_option('fchub_redsys_refund_attempt_recent', null));
        self::assertIsArray(get_option('fchub_redsys_refund_attempt_lock_old', null));
        self::assertIsArray(get_option('fchub_redsys_mit_attempt_submitted', null));
        self::assertIsArray(get_option('fchub_redsys_subscription_renewal_context_processed_recent', null));
    }

    public function testControllersFastPathExitWithoutRedsysQueryParams(): void
    {
        $_GET = ['page' => 'shop', 'filter' => 'shoes'];

        (new RedsysBrowserReturnController())->maybeRedirect();
        self::assertNull((new RedsysReceiptRedirectController())->resolveRedirectUrl());
        self::assertArrayNotHasKey('_fchub_redsys_last_redirect', $GLOBALS);
    }

    public function testAdvisoryLockWithLockFailsClosedOnContentionAndClampsNamespace(): void
    {
        $longName = RedsysAdvisoryLock::buildLockName(
            'very_long_namespace_exceeding_sixty_four_chars_if_unclamped_abcdef',
            'entity-123'
        );
        self::assertLessThanOrEqual(64, strlen($longName));

        $GLOBALS['wpdb'] = new class {
            public function prepare(string $query, int|string ...$args): string
            {
                return vsprintf(str_replace('%s', "'%s'", $query), $args);
            }

            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Mirrors wpdb::get_var().
            public function get_var(string $sql): string
            {
                unset($sql);

                return '0'; // Always contended
            }
        };

        $callbackExecuted = false;
        $result = RedsysAdvisoryLock::withLock(
            $longName,
            'fchub_redsys_test_lock_opt',
            30,
            0,
            static function () use (&$callbackExecuted): bool {
                $callbackExecuted = true;

                return true;
            },
            false
        );

        self::assertFalse($result);
        self::assertFalse($callbackExecuted);

        // Refund ledger, MIT ledger, and TransactionIndex must all fail closed under contention.
        $order = $this->makeOrder(['id' => 950]);
        $tx = $this->makeTransaction($order, ['id' => 951, 'uuid' => 'trx-contend-951']);
        $refundContext = new RedsysRefundContext('2417CONT9510', 'test', '999008881', '1');
        $refundLedger = new RedsysRefundAttemptLedger();
        self::assertFalse($refundLedger->reserve($tx, $refundContext, 500, 'EUR', 'AUTH01'));
        self::assertFalse($refundLedger->hasBlockingAttempt($tx, $refundContext, 500, 'EUR', 'AUTH01'));

        $mitContext = new RedsysMitRenewalContext(
            'sub-950',
            '2417MIT95001',
            1500,
            'EUR',
            'Renewal',
            1,
            'test',
            '999008881',
            '1',
            'sq7HjrUOBfKmC576ILgskD5srU870gJ7'
        );
        $mitLedger = new RedsysMitRenewalAttemptLedger();
        self::assertFalse($mitLedger->reserve(950, $mitContext));
        self::assertFalse($mitLedger->hasAttempt(950, $mitContext));

        $index = new RedsysTransactionIndex();
        $index->remember('2417IDX95001', 'trx-contend-951');
        self::assertSame('', $index->findTransactionUuid('2417IDX95001'));
    }

    public function testOptionMaintenancePaginatesPastNonPrunableRowsUsingOptionIdCursor(): void
    {
        $oldTimestamp = time() - (100 * 86400);
        $tableRows = [];

        // Seed 210 non-prunable rows occupying the lowest option_ids (legacy '1' and submitted MIT rows).
        for ($id = 1; $id <= 210; $id++) {
            $name = $id % 2 === 0
                ? 'fchub_redsys_subscription_renewal_context_processed_legacy_' . $id
                : 'fchub_redsys_mit_attempt_submitted_' . $id;
            $value = $id % 2 === 0 ? '1' : ['status' => 'submitted', 'reserved_at' => $oldTimestamp];
            update_option($name, $value, false);
            $tableRows[] = [
                'option_id' => $id,
                'option_name' => $name,
                'option_value' => is_array($value) ? serialize($value) : $value,
            ];
        }

        // Seed 3 expired terminal rows AFTER option_id 210.
        $expiredNames = [
            211 => 'fchub_redsys_refund_attempt_expired_211',
            212 => 'fchub_redsys_mit_attempt_expired_212',
            213 => 'fchub_redsys_subscription_renewal_context_processed_expired_213',
        ];
        foreach ($expiredNames as $id => $name) {
            $value = str_contains($name, 'processed_')
                ? ['processed_at' => $oldTimestamp]
                : ['status' => 'success', 'completed_at' => $oldTimestamp];
            update_option($name, $value, false);
            $tableRows[] = [
                'option_id' => $id,
                'option_name' => $name,
                'option_value' => serialize($value),
            ];
        }

        $GLOBALS['wpdb'] = new class ($tableRows) {
            public string $options = 'wp_options';

            /** @var list<int> */
            public array $seenAfterIds = [];

            /** @param list<array{option_id: int, option_name: string, option_value: string}> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Mirrors wpdb::esc_like().
            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function prepare(string $query, int|string ...$args): string
            {
                $afterId = (int) ($args[0] ?? 0);
                $limit = (int) ($args[6] ?? 200);

                return sprintf('AFTER:%d|LIMIT:%d|%s', $afterId, $limit, $query);
            }

            /** @return list<array{option_id: int, option_name: string, option_value: string}> */
            // phpcs:ignore PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Mirrors wpdb::get_results().
            public function get_results(string $sql, string $output = 'ARRAY_A'): array
            {
                unset($output);
                preg_match('/^AFTER:(\d+)\|LIMIT:(\d+)\|/', $sql, $m);
                $afterId = (int) ($m[1] ?? 0);
                $limit = (int) ($m[2] ?? 200);
                $this->seenAfterIds[] = $afterId;

                $filtered = array_values(array_filter(
                    $this->rows,
                    static fn (array $row): bool => $row['option_id'] > $afterId
                ));

                return array_slice($filtered, 0, $limit);
            }
        };

        $deleted = (new RedsysOptionMaintenance())->pruneExpiredOptions(batchLimit: 200, maxScan: 500);

        self::assertSame(3, $deleted);
        self::assertSame([0, 200], $GLOBALS['wpdb']->seenAfterIds);
        foreach ($expiredNames as $name) {
            self::assertNull(get_option($name, null));
        }
        // Non-prunable rows remain untouched.
        self::assertSame('1', get_option('fchub_redsys_subscription_renewal_context_processed_legacy_2', null));
    }
}
