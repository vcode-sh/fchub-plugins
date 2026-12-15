<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Bootstrap;

use FChubCustomerPortal\Bootstrap\Plugin;
use PHPUnit\Framework\TestCase;

final class PluginTest extends TestCase
{
    public function testDependencyNoticeModulesRemainRegisteredWithoutFluentCart(): void
    {
        self::assertFalse(defined('FLUENTCART_VERSION'));
        $previous = $GLOBALS['fchub_cp_test_actions'] ?? null;
        $previousFilters = $GLOBALS['fchub_cp_test_filters'] ?? null;
        $previousRegistrations = $GLOBALS['fchub_cp_test_filter_registration'] ?? null;
        $GLOBALS['fchub_cp_test_actions'] = [];
        try {
            Plugin::boot();
            ($GLOBALS['fchub_cp_test_actions']['plugins_loaded'][0]['callback'])();
            self::assertArrayHasKey('admin_notices', $GLOBALS['fchub_cp_test_actions']);
            self::assertArrayHasKey('init', $GLOBALS['fchub_cp_test_actions']);
        } finally {
            if ($previous === null) {
                unset($GLOBALS['fchub_cp_test_actions']);
            } else {
                $GLOBALS['fchub_cp_test_actions'] = $previous;
            }
            foreach (['filters' => $previousFilters, 'filter_registration' => $previousRegistrations] as $key => $value) {
                if ($value === null) {
                    unset($GLOBALS['fchub_cp_test_' . $key]);
                } else {
                    $GLOBALS['fchub_cp_test_' . $key] = $value;
                }
            }
        }
    }
}
