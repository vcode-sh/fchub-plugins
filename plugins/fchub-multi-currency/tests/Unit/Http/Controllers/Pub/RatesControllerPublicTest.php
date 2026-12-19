<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Tests\Unit\Http\Controllers\Pub;

use FChubMultiCurrency\Http\Controllers\Pub\RatesController;
use FChubMultiCurrency\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class RatesControllerPublicTest extends TestCase
{
    #[Test]
    public function testProviderFieldIsNotExposedInPublicResponse(): void
    {
        $this->setOption('fchub_mc_settings', [
            'base_currency' => 'USD',
            'display_currencies' => [['code' => 'EUR']],
        ]);

        // Mock a rate result from the database (ARRAY_A format)
        $this->setWpdbMockResults([
            [
                'base_currency'  => 'USD',
                'quote_currency' => 'EUR',
                'rate'           => '0.92000000',
                'provider'       => 'exchange_rate_api',
                'fetched_at'     => '2025-01-01 12:00:00',
            ],
        ]);

        $controller = new RatesController();
        $request = new \WP_REST_Request('GET', '/');

        $response = $controller->index($request);
        $data = $response->get_data();

        $this->assertSame(200, $response->get_status());
        $this->assertArrayHasKey('data', $data);
        $this->assertArrayHasKey('rates', $data['data']);

        foreach ($data['data']['rates'] as $rate) {
            $this->assertArrayNotHasKey(
                'provider',
                $rate,
                'Provider field must not be exposed in the public /rates response'
            );
        }
    }

    #[Test]
    public function testPublicResponseContainsExpectedFields(): void
    {
        $this->setOption('fchub_mc_settings', [
            'base_currency' => 'USD',
            'display_currencies' => [['code' => 'GBP']],
        ]);

        $this->setWpdbMockResults([
            [
                'base_currency'  => 'USD',
                'quote_currency' => 'GBP',
                'rate'           => '0.79000000',
                'provider'       => 'ecb',
                'fetched_at'     => '2025-03-01 10:00:00',
            ],
        ]);

        $controller = new RatesController();
        $request = new \WP_REST_Request('GET', '/');

        $response = $controller->index($request);
        $data = $response->get_data();

        $this->assertSame('USD', $data['data']['base_currency']);
        $this->assertCount(1, $data['data']['rates']);

        $rate = $data['data']['rates'][0];
        $this->assertArrayHasKey('base_currency', $rate);
        $this->assertArrayHasKey('quote_currency', $rate);
        $this->assertArrayHasKey('rate', $rate);
        $this->assertArrayHasKey('fetched_at', $rate);
    }

    #[Test]
    public function testPublicResponseOmitsHistoricalRatesForRemovedCurrencies(): void
    {
        $this->setOption('fchub_mc_settings', [
            'base_currency' => 'USD',
            'display_currencies' => [['code' => 'EUR']],
        ]);
        $this->setWpdbMockResults([
            [
                'base_currency' => 'USD',
                'quote_currency' => 'EUR',
                'rate' => '0.92000000',
                'provider' => 'ecb',
                'fetched_at' => '2026-08-16 10:00:00',
            ],
            [
                'base_currency' => 'USD',
                'quote_currency' => 'JPY',
                'rate' => '147.00000000',
                'provider' => 'ecb',
                'fetched_at' => '2026-08-16 10:00:00',
            ],
        ]);

        $response = (new RatesController())->index(new \WP_REST_Request('GET', '/'));
        $rates = $response->get_data()['data']['rates'];

        $this->assertSame(['EUR'], array_column($rates, 'quote_currency'));
        $this->assertSame('public, max-age=300', $response->get_headers()['Cache-Control'] ?? null);
    }

    #[Test]
    public function testPublicRatesEndpointUsesBaseRateCacheOnSubsequentRequests(): void
    {
        $this->setOption('fchub_mc_settings', [
            'base_currency' => 'USD',
            'display_currencies' => [['code' => 'EUR']],
        ]);
        $this->setWpdbMockResults([[
            'base_currency'  => 'USD',
            'quote_currency' => 'EUR',
            'rate'           => '0.92000000',
            'provider'       => 'ecb',
            'fetched_at'     => '2026-08-16 10:00:00',
        ]]);

        $controller = new RatesController();
        $GLOBALS['wpdb']->resetQueries();
        $controller->index(new \WP_REST_Request('GET', '/'));
        $firstCount = count($GLOBALS['wpdb']->queries);

        $GLOBALS['wpdb']->resetQueries();
        $second = $controller->index(new \WP_REST_Request('GET', '/'));

        $this->assertGreaterThan(0, $firstCount);
        $this->assertSame([], $GLOBALS['wpdb']->queries);
        $this->assertSame(['EUR'], array_column($second->get_data()['data']['rates'], 'quote_currency'));
    }
}
