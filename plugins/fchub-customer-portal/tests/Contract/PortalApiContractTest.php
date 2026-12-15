<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Contract;

final class PortalApiContractTest extends ContractTestCase
{
    public function testSequentialCallsAreIndependent(): void
    {
        $baseline = $this->api->orders(1, '');
        self::assertSame(1, $baseline->total);
        $filtered = $this->api->orders(1, 'fchub-cp-no-match-' . wp_generate_password(8, false));
        $again = $this->api->orders(1, '');
        self::assertSame(0, $filtered->total);
        self::assertSame($baseline->total, $again->total);
        self::assertCount(count($baseline->items), $again->items);
    }

    public function testEveryReaderHydratesRepresentativeRealResponses(): void
    {
        $dashboard = $this->api->dashboard();
        $orders = $this->api->orders(1, '');
        self::assertCount(1, $orders->items);
        $order = $this->api->order($orders->items[0]->uuid);
        $subscriptions = $this->api->subscriptions(1);
        self::assertCount(1, $subscriptions->items);
        $subscription = $this->api->subscription($subscriptions->items[0]->uuid);
        $downloads = $this->api->downloads(1);
        $profile = $this->api->profile();

        self::assertCount(1, $dashboard->recentOrders);
        self::assertNotNull($order);
        self::assertSame($this->fixture->orderUuid, $order->uuid);
        self::assertCount(1, $order->lines);
        self::assertSame('Contract Download', $order->lines[0]->title);
        self::assertCount(1, $order->transactions);
        self::assertNotSame('', $order->billingAddressText);
        self::assertNotSame('', $order->shippingAddressText);
        self::assertNotNull($subscription);
        self::assertSame($this->fixture->subscriptionUuid, $subscription->uuid);
        self::assertSame($order->uuid, $subscription->orderUuid);
        self::assertCount(1, $subscription->transactions);
        self::assertSame('visa', $subscription->cardBrand);
        self::assertSame('0042', $subscription->cardLastFour);
        self::assertCount(1, $downloads->items);
        self::assertSame('Contract file', $downloads->items[0]->title);
        self::assertStringContainsString('download-by-id', $downloads->items[0]->url);
        self::assertNotSame('', $profile->email);
        self::assertCount(1, $profile->billing);
        self::assertCount(1, $profile->shipping);
        self::assertSame('1 Contract Street', $profile->billing[0]->address1);
        self::assertSame('1 Contract Street', $profile->shipping[0]->address1);
    }

    public function testForeignOrMissingUuidIsNull(): void
    {
        self::assertNull($this->api->order($this->fixture->foreignOrderUuid));
        self::assertNull($this->api->subscription($this->fixture->foreignSubscriptionUuid));
        self::assertNull($this->api->order('fchub-cp-missing-' . wp_generate_password(8, false)));
        self::assertNull($this->api->subscription('fchub-cp-missing-' . wp_generate_password(8, false)));
    }
}
