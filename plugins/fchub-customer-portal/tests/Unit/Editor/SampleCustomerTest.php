<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Editor;

use FChubCustomerPortal\Editor\SampleCustomer;
use FChubCustomerPortal\FluentCart\PortalApi;
use FluentCart\Api\Resource\CustomerResource;
use PHPUnit\Framework\TestCase;

final class SampleCustomerTest extends TestCase
{
    public function testFictionalRowsHydrateThroughTheExistingApiWithoutRealReads(): void
    {
        CustomerResource::$linkCalls = [];
        $api = new PortalApi(new SampleCustomer());
        self::assertSame('sample-order-1', $api->orders(1, '')->items[0]->uuid);
        self::assertSame('INV-SAMPLE-001', $api->orders(1, '')->items[0]->invoiceNo);
        self::assertSame('active', $api->subscriptions(1)->items[0]->status);
        self::assertSame('Getting started.pdf', $api->downloads(1)->items[0]->title);
        self::assertSame([], $api->orders(2, '')->items);
        self::assertSame([], $api->subscriptions(2)->items);
        self::assertSame([], $api->downloads(2)->items);
        self::assertSame([], CustomerResource::$linkCalls);
        self::assertSame(404, (new SampleCustomer())->get('profile', [])->status);
    }
}
