<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Unit\Support;

use FChubPaymentPlans\FluentCart\BalanceSettlementCompatibilityHooks;
use FChubPaymentPlans\Support\Constants;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class BalanceSettlementCompatibilityHooksTest extends PluginTestCase
{
    public function testExpectedLicenseCountDropsToZeroForSettlementItemsAndLeavesRegularOrdersUntouched(): void
    {
        $hooks = new BalanceSettlementCompatibilityHooks();

        self::assertSame(0, $hooks->expectedLicenseCount(3, [
            'order_items' => [[
                'other_info' => [
                    'fchub_payment_plan_balance' => [
                        Constants::BALANCE_ORDER_SETTLEMENT_KEY => 'yes',
                    ],
                ],
            ]],
        ]));

        self::assertSame(3, $hooks->expectedLicenseCount(3, [
            'order_items' => [[
                'other_info' => [],
            ]],
        ]));
    }

    public function testDownloadsAndLicenseCreationAreBlockedForBalanceOrdersButAllowedForDepositAndRegularOrders(): void
    {
        $hooks = new BalanceSettlementCompatibilityHooks();
        $downloads = [['title' => 'File.zip']];
        $balanceOrder = $this->orderWithRole('balance');
        $depositOrder = $this->orderWithRole('deposit');
        $regularOrder = $this->orderWithRole('');

        self::assertSame([], $hooks->filterDownloads($downloads, ['order' => $balanceOrder]));
        self::assertSame($downloads, $hooks->filterDownloads($downloads, ['order' => $depositOrder]));
        self::assertSame($downloads, $hooks->filterDownloads($downloads, ['order' => $regularOrder]));

        self::assertFalse($hooks->blockSettlementDownloads(true, ['orders' => [$balanceOrder]]));
        self::assertTrue($hooks->blockSettlementDownloads(true, ['orders' => [$depositOrder]]));

        $blockedLicense = $hooks->blockLicenseCreation(['license_id' => 1], ['order' => $balanceOrder]);
        self::assertInstanceOf(\WP_Error::class, $blockedLicense);
        self::assertSame('fchub_payment_plan_balance_settlement_license_blocked', $blockedLicense->get_error_code());

        self::assertSame(['license_id' => 1], $hooks->blockLicenseCreation(['license_id' => 1], ['order' => $depositOrder]));
    }

    public function testFilterOrderViewNormalizesSettlementOrdersAndLeavesRegularOrdersUntouched(): void
    {
        $hooks = new BalanceSettlementCompatibilityHooks();
        $settlementByItem = [
            'id' => 950,
            'invoice_no' => '',
            'licenses' => [['id' => 1]],
            'has_missing_licenses' => true,
            'order_items' => [[
                'post_title' => 'Payment plan balance',
                'title' => 'Scheduled balance',
                'other_info' => [
                    'fchub_payment_plan_balance' => [
                        Constants::BALANCE_ORDER_SETTLEMENT_KEY => 'yes',
                        'source_order_invoice_no' => 'INV-100',
                        'source_product_title' => 'Summer Workshop',
                    ],
                ],
            ]],
        ];

        $filtered = $hooks->filterOrderView($settlementByItem, []);
        self::assertSame('INV-100 / balance', $filtered['invoice_no']);
        self::assertSame('#INV-100', $filtered['payment_plan_source_reference']);
        self::assertSame([], $filtered['licenses']);
        self::assertFalse($filtered['has_missing_licenses']);
        self::assertSame('Summer Workshop', $filtered['order_items'][0]['post_title']);
        self::assertSame('Remaining balance', $filtered['order_items'][0]['title']);

        $settlementByConfig = [
            'id' => 951,
            'invoice_no' => 'INV-951',
            'config' => [Constants::BALANCE_ORDER_SETTLEMENT_KEY => 'yes'],
            'licenses' => [['id' => 2]],
            'has_missing_licenses' => true,
            'order_items' => [],
        ];
        $filteredConfig = $hooks->filterOrderView($settlementByConfig, []);
        self::assertSame([], $filteredConfig['licenses']);
        self::assertFalse($filteredConfig['has_missing_licenses']);

        $regularOrder = [
            'id' => 952,
            'invoice_no' => 'INV-952',
            'licenses' => [['id' => 3]],
            'has_missing_licenses' => true,
            'order_items' => [[
                'post_title' => 'Regular Product',
                'title' => 'Standard',
                'other_info' => [],
            ]],
        ];
        self::assertSame($regularOrder, $hooks->filterOrderView($regularOrder, []));
    }

    private function orderWithRole(string $role): object
    {
        return new class ($role) {
            public function __construct(private readonly string $role)
            {
            }

            public function getMeta(string $key, mixed $default = null): mixed
            {
                return $key === Constants::ORDER_META_ROLE ? $this->role : $default;
            }
        };
    }
}
