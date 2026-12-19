<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Tests\Unit\Storage;

use FChubMultiCurrency\Storage\RatesCacheStore;
use FChubMultiCurrency\Tests\Support\MockBuilder;
use FChubMultiCurrency\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class RatesCacheStoreTest extends TestCase
{
    #[Test]
    public function testGetReturnsNullWhenNotCached(): void
    {
        $store = new RatesCacheStore();

        $result = $store->get('USD', 'EUR');

        $this->assertNull($result);
    }

    #[Test]
    public function testSetThenGetReturnsRate(): void
    {
        $rate = MockBuilder::exchangeRate();
        $store = new RatesCacheStore();

        $store->set($rate);
        $result = $store->get('USD', 'EUR');

        $this->assertNotNull($result);
        $this->assertSame('0.92000000', $result->rate);
    }

    #[Test]
    public function testFlushClearsCache(): void
    {
        $rate = MockBuilder::exchangeRate();
        $store = new RatesCacheStore();

        $store->set($rate);
        $store->flush();

        $result = $store->get('USD', 'EUR');
        $this->assertNull($result);
    }

    #[Test]
    public function testAlbanianLekPairKeyNeverCollidesWithBaseMapKey(): void
    {
        $store = new RatesCacheStore();
        $lekToUsd = MockBuilder::exchangeRate([
            'base_currency'  => 'ALL',
            'quote_currency' => 'USD',
            'rate'           => '0.01050000',
        ]);
        $usdToEur = MockBuilder::exchangeRate([
            'base_currency'  => 'USD',
            'quote_currency' => 'EUR',
            'rate'           => '0.92000000',
        ]);

        $store->set($lekToUsd);
        $store->setAllForBase('USD', [$usdToEur]);

        $fetchedPair = $store->get('ALL', 'USD');
        $fetchedMap = $store->getAllForBase('USD');

        $this->assertNotNull($fetchedPair);
        $this->assertSame('ALL', $fetchedPair->baseCurrency);
        $this->assertSame('0.01050000', $fetchedPair->rate);
        $this->assertNotNull($fetchedMap);
        $this->assertArrayHasKey('EUR', $fetchedMap);
        $this->assertSame('0.92000000', $fetchedMap['EUR']->rate);
    }

    #[Test]
    public function testMarkMissingIsReturnedByLookupAndClearedWhenRateIsSet(): void
    {
        $store = new RatesCacheStore();

        $this->assertSame(['hit' => false, 'rate' => null], $store->lookup('USD', 'JPY'));

        $store->markMissing('USD', 'JPY');
        $this->assertTrue($store->isMissing('USD', 'JPY'));
        $this->assertSame(['hit' => true, 'rate' => null], $store->lookup('USD', 'JPY'));

        $jpyRate = MockBuilder::exchangeRate([
            'base_currency'  => 'USD',
            'quote_currency' => 'JPY',
            'rate'           => '150.00000000',
        ]);
        $store->set($jpyRate);

        $this->assertFalse($store->isMissing('USD', 'JPY'));
        $entry = $store->lookup('USD', 'JPY');
        $this->assertTrue($entry['hit']);
        $this->assertSame('150.00000000', $entry['rate']?->rate);
    }
}
