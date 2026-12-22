<?php

declare(strict_types=1);

namespace FChubRedsys\Tests\Unit;

use FChubRedsys\Gateway\RedsysDiagnosticsRedactor;
use FChubRedsys\Gateway\RedsysGatewayLogger;
use FChubRedsys\Gateway\RedsysNotificationSnapshotBuilder;
use FChubRedsys\Support\AdminNotice;
use FChubRedsys\Support\Assets;
use FChubRedsys\Support\ObjectAccess;
use FChubRedsys\Tests\Support\RedsysTestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class RedsysSecurityAndLoggingTest extends RedsysTestCase
{
    public function testRedactorStripsSecretsAndMasksCardNumbersInArraysAndText(): void
    {
        $redactor = new RedsysDiagnosticsRedactor();

        $redactedArray = $redactor->redact([
            'Ds_MerchantParameters' => 'merchant-blob',
            'Ds_Signature' => 'signed-payload',
            'live_signature_key' => 'live-secret',
            'card_number' => '4111 1111 1111 1111',
            'merchantIdentifier' => 'cof-token-1',
            'nested' => ['api_secret' => 'nested-secret'],
            'safe' => 'EUR',
        ]);

        self::assertSame('[redacted]', $redactedArray['Ds_MerchantParameters']);
        self::assertSame('[redacted]', $redactedArray['Ds_Signature']);
        self::assertSame('[redacted]', $redactedArray['live_signature_key']);
        self::assertSame('[redacted]', $redactedArray['merchantIdentifier']);
        self::assertSame('[redacted]', $redactedArray['nested']['api_secret']);
        self::assertSame('************1111', $redactedArray['card_number']);
        self::assertSame('EUR', $redactedArray['safe']);

        $redactedText = $redactor->redactText(
            'Ds_Signature=signed-payload live_signature_key="very-secret" token=bearer-123 card 4111-1111-1111-1111'
        );
        self::assertStringNotContainsString('signed-payload', $redactedText);
        self::assertStringNotContainsString('very-secret', $redactedText);
        self::assertStringNotContainsString('bearer-123', $redactedText);
        self::assertStringNotContainsString('4111-1111-1111-1111', $redactedText);
        self::assertStringContainsString('************1111', $redactedText);
    }

    public function testNotificationSnapshotDropsUnknownFieldsAndMasksSensitiveValues(): void
    {
        $snapshot = (new RedsysNotificationSnapshotBuilder())->build([
            'Ds_Order' => '2417A91C4D2F',
            'Ds_Response' => '0000',
            'Ds_AuthorisationCode' => 'A1B2C3',
            'Ds_Merchant_Identifier' => 'card-token-1',
            'Ds_Merchant_Cof_Txnid' => 'cof-99',
            'Ds_ExpiryDate' => '1228',
            'Ds_Card_Number' => '4111111111111111',
            'Ds_UnexpectedSecret' => 'must-not-be-saved',
        ]);

        self::assertArrayNotHasKey('Ds_UnexpectedSecret', $snapshot);
        self::assertSame('******', $snapshot['Ds_AuthorisationCode']);
        self::assertSame('********en-1', $snapshot['Ds_Merchant_Identifier']);
        self::assertSame('**f-99', $snapshot['Ds_Merchant_Cof_Txnid']);
        self::assertSame('****', $snapshot['Ds_ExpiryDate']);
        self::assertSame('************1111', $snapshot['Ds_Card_Number']);
    }

    public function testGatewayLoggerWritesHumanReadableRedactedLogsWithoutRawJson(): void
    {
        $order = $this->makeOrder(['id' => 888]);
        $transaction = $this->makeTransaction($order, [
            'order_id' => 0,
            'uuid' => 'trx-log',
        ]);
        $logger = new RedsysGatewayLogger();

        $logger->log(
            'Redsys handoff failed',
            'Redsys requires a positive payment amount. signature_key=secret-123 4111111111111111',
            $transaction,
            'error',
            ['source' => 'checkout_start']
        );

        self::assertCount(1, $GLOBALS['_fchub_redsys_test_logs']);
        $log = $GLOBALS['_fchub_redsys_test_logs'][0];

        self::assertSame('order', $log['context']['module_name']);
        self::assertSame(888, $log['context']['module_id']);
        self::assertStringNotContainsString('{"context":', $log['content']);
        self::assertStringNotContainsString('secret-123', $log['content']);
        self::assertStringNotContainsString('4111111111111111', $log['content']);
        self::assertStringContainsString('(Source: checkout start)', $log['content']);
        self::assertStringContainsString('************1111', $log['content']);
    }

    public function testGatewayLoggerUsesPaymentModuleAndNullIdWhenNoOrderExists(): void
    {
        (new RedsysGatewayLogger())->log('Redsys callback rejected', 'Invalid signature.');

        $log = $GLOBALS['_fchub_redsys_test_logs'][0];

        self::assertSame('payment', $log['context']['module_name']);
        self::assertNull($log['context']['module_id']);
        self::assertSame('Invalid signature.', $log['content']);
    }

    public function testObjectAccessHandlesNullAndNonScalarPropertiesSafely(): void
    {
        $plain = (object) [
            'currency' => null,
            'nested' => ['not-a-string'],
            'obj' => new \stdClass(),
            'amount' => '1450',
            'empty_amount' => '',
            'bad_amount' => 'not-a-number',
            'bool_amount' => false,
        ];

        $magic = new class () {
            /** @var array<string, mixed> */
            private array $bag = ['uuid' => 'magic-trx-1', 'total' => '2500'];

            public function __get(string $name): mixed
            {
                return $this->bag[$name] ?? null;
            }

            public function __isset(string $name): bool
            {
                return isset($this->bag[$name]);
            }
        };

        self::assertSame('EUR', ObjectAccess::get($plain, 'currency', 'EUR'));
        self::assertSame('EUR', ObjectAccess::getString($plain, 'currency', 'EUR'));
        self::assertSame('fallback', ObjectAccess::getString($plain, 'nested', 'fallback'));
        self::assertSame('fallback', ObjectAccess::getString($plain, 'obj', 'fallback'));
        self::assertSame(99, ObjectAccess::getInt($plain, 'nested', 99));
        self::assertSame(99, ObjectAccess::getInt($plain, 'obj', 99));
        self::assertSame(99, ObjectAccess::getInt($plain, 'empty_amount', 99));
        self::assertSame(99, ObjectAccess::getInt($plain, 'bad_amount', 99));
        self::assertSame(99, ObjectAccess::getInt($plain, 'bool_amount', 99));
        self::assertSame(1450, ObjectAccess::getInt($plain, 'amount'));
        self::assertSame('magic-trx-1', ObjectAccess::getString($magic, 'uuid'));
        self::assertSame(2500, ObjectAccess::getInt($magic, 'total'));
    }

    public function testAssetsNormalizesSchemeAndFallsBackCleanlyForMissingFiles(): void
    {
        self::assertSame(FCHUB_REDSYS_VERSION, Assets::version('assets/does-not-exist.js'));
        self::assertStringStartsWith(FCHUB_REDSYS_VERSION . '.', Assets::version('assets/redsys-checkout.js'));
        self::assertStringEndsWith('/assets/redsys-checkout.js', Assets::url('/assets/redsys-checkout.js'));
    }

    #[RunInSeparateProcess]
    public function testAdminNoticeEscapesOutputAndRespectsCapabilities(): void
    {
        $settings = $this->makeSettings([
            'is_active' => 'yes',
            'test_merchant_code' => '',
            'test_terminal' => '',
            'test_signature_key' => '',
        ]);

        // Without capability, notice stays hidden.
        $GLOBALS['_fchub_redsys_test_current_user_can'] = false;
        ob_start();
        (new AdminNotice($settings))->renderMissingFluentCart();
        self::assertSame('', (string) ob_get_clean());

        // Without FluentCart active, renders missing FluentCart notice.
        $GLOBALS['_fchub_redsys_test_current_user_can'] = true;
        ob_start();
        (new AdminNotice($settings))->renderMissingFluentCart();
        $missingPluginOutput = (string) ob_get_clean();
        self::assertStringContainsString('requires FluentCart', $missingPluginOutput);

        // With FluentCart active and missing credentials, renders missing credentials notice.
        if (!defined('FLUENTCART_VERSION')) {
            define('FLUENTCART_VERSION', '2.3.5');
        }

        ob_start();
        (new AdminNotice($settings))->renderMissingFluentCart();
        $visibleOutput = (string) ob_get_clean();
        self::assertStringContainsString('notice-error', $visibleOutput);
        self::assertStringContainsString('merchant code, terminal, signature key', $visibleOutput);
    }

    #[RunInSeparateProcess]
    public function testUninstallRemovesAllPluginOptionsSettingsAndScheduledActionsWithoutTouchingUnrelatedData(): void
    {
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'fchub-redsys/fchub-redsys.php');
        }

        $GLOBALS['_fchub_redsys_test_options'] = [
            'fchub_redsys_mit_attempt_abc' => ['status' => 'completed'],
            'fchub_redsys_mit_attempt_lock_abc' => ['token' => 't1'],
            'fchub_redsys_subscription_renewal_context_1' => ['attempt' => 1],
            'fchub_redsys_signed_response_lock_1' => ['token' => 't2'],
            'fchub_redsys_refund_attempt_lock_1' => ['token' => 't3'],
            'fchub_redsys_refund_attempt_1' => ['status' => 'completed'],
            'fchub_redsys_transaction_index_1' => ['uuid' => 'u1'],
            'fchub_redsys_diagnostics_last_error' => ['message' => 'err'],
            'fchub_redsys_diagnostics_last_notification' => ['order' => '1234'],
            '_transient_fchub_redsys_cache' => 'cached',
            '_transient_timeout_fchub_redsys_cache' => 9999999999,
            'fchubXredsys_unrelated' => 'keep-me',
            'blogname' => 'Test Shop',
        ];

        $metaDeletes = [];
        // phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- Fake wpdb stub must mirror WordPress wpdb method names.
        $fakeWpdb = new class ($metaDeletes) {
            public string $prefix = 'wp_';
            public string $options = 'wp_options';

            /** @var list<array{table: string, where: array<string, mixed>}> */
            public array $deletedMeta = [];

            /** @param list<array{table: string, where: array<string, mixed>}> $metaDeletes */
            public function __construct(array &$metaDeletes)
            {
                $this->deletedMeta = &$metaDeletes;
            }

            public function esc_like(string $text): string
            {
                return addcslashes($text, '_%\\');
            }

            public function prepare(string $query, mixed ...$args): string
            {
                return $query . '::' . implode('|', array_map(static fn (mixed $v): string => (string) $v, $args));
            }

            /** @return list<string> */
            public function get_col(string $prepared): array
            {
                $parts = explode('::', $prepared, 2);
                $pattern = $parts[1] ?? '';

                // Emulate SQL LIKE semantics: \_ is literal '_', unescaped '_' is '.', '%' is '.*'.
                $regex = '/\A';
                $len = strlen($pattern);
                for ($i = 0; $i < $len; $i++) {
                    if ($pattern[$i] === '\\' && $i + 1 < $len) {
                        $regex .= preg_quote($pattern[++$i], '/');
                    } elseif ($pattern[$i] === '%') {
                        $regex .= '.*';
                    } elseif ($pattern[$i] === '_') {
                        $regex .= '.';
                    } else {
                        $regex .= preg_quote($pattern[$i], '/');
                    }
                }
                $regex .= '\z/';

                $matches = [];
                foreach (array_keys($GLOBALS['_fchub_redsys_test_options']) as $name) {
                    if (preg_match($regex, (string) $name) === 1) {
                        $matches[] = (string) $name;
                    }
                }

                return $matches;
            }

            public function get_var(string $prepared): ?string
            {
                if (str_contains($prepared, 'SHOW TABLES LIKE')) {
                    return $this->prefix . 'fct_meta';
                }

                return null;
            }

            /**
             * @param array<string, mixed> $where
             * @param list<string> $whereFormat
             */
            public function delete(string $table, array $where, array $whereFormat = []): int
            {
                unset($whereFormat);
                $this->deletedMeta[] = ['table' => $table, 'where' => $where];

                return 1;
            }
        };
        // phpcs:enable PSR1.Methods.CamelCapsMethodName.NotCamelCaps

        $GLOBALS['wpdb'] = $fakeWpdb;

        require FCHUB_REDSYS_PATH . 'uninstall.php';

        self::assertSame(
            [
                'fchubXredsys_unrelated' => 'keep-me',
                'blogname' => 'Test Shop',
            ],
            $GLOBALS['_fchub_redsys_test_options']
        );
        self::assertCount(1, $metaDeletes);
        self::assertSame('wp_fct_meta', $metaDeletes[0]['table']);
        self::assertSame(
            [
                'meta_key' => 'fluent_cart_payment_settings_redsys',
                'object_type' => 'option',
            ],
            $metaDeletes[0]['where']
        );
    }
}
