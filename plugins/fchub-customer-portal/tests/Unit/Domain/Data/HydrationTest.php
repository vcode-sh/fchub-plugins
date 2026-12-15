<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Domain\Data;

use FChubCustomerPortal\Domain\Data\AddressType;
use FChubCustomerPortal\Domain\Data\DashboardSummary;
use FChubCustomerPortal\Domain\Data\Download;
use FChubCustomerPortal\Domain\Data\Fields;
use FChubCustomerPortal\Domain\Data\Order;
use FChubCustomerPortal\Domain\Data\OrderSummary;
use FChubCustomerPortal\Domain\Data\Page;
use FChubCustomerPortal\Domain\Data\PortalDataError;
use FChubCustomerPortal\Domain\Data\Profile;
use FChubCustomerPortal\Domain\Data\Subscription;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use PHPUnit\Framework\TestCase;

final class HydrationTest extends TestCase
{
    public function testOrderDetailKeepsMinorUnitsAndAddsDiscounts(): void
    {
        $body = ApiFixtures::order();
        $body['order']['coupon_discount_total'] = 40;
        $body['order']['manual_discount_total'] = 60;
        $order = Order::fromApi(Fields::of($body['order'], 'order'), Fields::of($body, 'response')->htmlParts('section_parts'));

        self::assertSame(4900, $order->total->minor);
        self::assertSame('PLN', $order->total->currency);
        self::assertSame(100, $order->discount->minor);
        self::assertSame(0, $order->refunded->minor);
        self::assertSame(1, $order->lines[0]->quantity);
        self::assertSame('Lifetime', $order->lines[0]->variationTitle);
        self::assertSame(4900, $order->transactions[0]->total->minor);
        self::assertSame(['before_summary' => '', 'end_of_order' => '<div>addon</div>'], $order->sectionParts);
    }

    public function testOrderDetailHydratesFeesAndKeepsSignupDescriptionOnItsParent(): void
    {
        $body = ApiFixtures::order();
        $body['order']['order_items'] = [
            [
                'id' => 11, 'post_title' => '', 'title' => 'Handling fee', 'quantity' => 1,
                'unit_price' => 250, 'subtotal' => 250, 'payment_type' => 'fee', 'meta_lines' => [],
                'extra_amount' => 0, 'image' => '', 'variant_image' => '', 'url' => '', 'line_meta' => [],
            ],
            [
                'id' => 12, 'variation_id' => 4, 'product_id' => 3, 'post_title' => 'Membership',
                'title' => 'Monthly', 'variation_display_title' => 'Monthly', 'quantity' => '1',
                'unit_price' => 1900, 'subtotal' => 1900, 'payment_type' => 'subscription',
                'meta_lines' => [['label' => 'Signup Fee', 'value' => 'PLN 10.00']], 'extra_amount' => 1000,
                'image' => '', 'variant_image' => '', 'url' => '', 'line_meta' => [],
                'coupon_discount' => 100, 'discount_total' => 100, 'line_total' => 1800,
            ],
            ['id' => 13, 'payment_type' => 'signup_fee', 'object_id' => 4, 'line_meta' => []],
        ];

        $order = Order::fromApi(Fields::of($body['order'], 'order'), []);

        self::assertCount(2, $order->lines);
        self::assertSame('Handling fee', $order->lines[0]->title);
        self::assertSame(250, $order->lines[0]->lineTotal->minor);
        self::assertSame([], $order->lines[0]->metaLines);
        self::assertSame(1800, $order->lines[1]->lineTotal->minor);
        self::assertSame([['label' => 'Signup Fee', 'value' => 'PLN 10.00']], $order->lines[1]->metaLines);
    }

    public function testOrderLineRejectsMalformedMetaLines(): void
    {
        $body = ApiFixtures::order();
        $body['order']['order_items'][0]['meta_lines'] = ['label' => 'Signup Fee'];

        $this->expectException(PortalDataError::class);
        $this->expectExceptionMessage('order.order_items[0].meta_lines: expected list');

        Order::fromApi(Fields::of($body['order'], 'order'), []);
    }

    public function testRenamedFluentCartFieldFailsWithItsPath(): void
    {
        $body = ApiFixtures::order();
        $body['order']['order_items'][0]['line_total_amount'] = $body['order']['order_items'][0]['line_total'];
        unset($body['order']['order_items'][0]['line_total']);

        $this->expectException(PortalDataError::class);
        $this->expectExceptionMessage('order.order_items[0].line_total: missing');

        Order::fromApi(Fields::of($body['order'], 'order'), []);
    }

    public function testSubscriptionStatusPrefersFluentCartsOverride(): void
    {
        $plain = Subscription::fromApi(Fields::of(ApiFixtures::subscription()['subscription'], 's'), []);
        $overridden = Subscription::fromApi(Fields::of(ApiFixtures::subscription('trialing')['subscription'], 's'), []);

        self::assertSame('active', $plain->status);
        self::assertSame('trialing', $overridden->status);
        self::assertSame(1900, $plain->recurring->minor);
        self::assertSame(3, $plain->billCount);
        self::assertSame('', $plain->cardLastFour);
        self::assertSame('ord-1', $plain->orderUuid);
        self::assertTrue($plain->actions->canUpdatePaymentMethod);
        self::assertFalse($plain->actions->canPause);
    }

    public function testEmptyDownloadsPageNormalisesLastPage(): void
    {
        $page = Page::fromApi(Fields::of(ApiFixtures::downloads(0), 'r')->fields('downloads'), Download::fromApi(...));

        self::assertSame([], $page->items);
        self::assertSame(1, $page->lastPage);
        self::assertFalse($page->hasNext());
        self::assertFalse($page->hasPrevious());
    }

    public function testOrdersPageMapsRows(): void
    {
        $page = Page::fromApi(Fields::of(ApiFixtures::orders(), 'r')->fields('orders'), OrderSummary::fromApi(...));

        self::assertInstanceOf(OrderSummary::class, $page->items[0]);
        self::assertSame(['Course'], $page->items[0]->productTitles);
        self::assertSame(0, $page->items[0]->renewalsCount);
    }

    public function testProfileSplitsAddressesAndReadsPrimaryFlag(): void
    {
        $profile = Profile::fromApi(Fields::of(ApiFixtures::profile(), 'r')->fields('data'));

        self::assertSame(AddressType::Billing, $profile->billing[0]->type);
        self::assertTrue($profile->billing[0]->isPrimary);
        self::assertFalse($profile->shipping[0]->isPrimary);
        self::assertSame('', $profile->billing[0]->phone);
        self::assertSame('Street 1, 60-001 Poznań, Poland', $profile->billing[0]->fullAddress);
    }

    public function testUnknownAddressTypeIsRejected(): void
    {
        $raw = ApiFixtures::address();
        $raw['type'] = 'pickup';

        $this->expectExceptionMessage('a.type: expected billing|shipping');

        \FChubCustomerPortal\Domain\Data\Address::fromApi(Fields::of($raw, 'a'));
    }

    public function testDashboardReadsFluentCartsSectionsPartsSpelling(): void
    {
        $summary = DashboardSummary::fromApi(Fields::of(ApiFixtures::index(), 'index'));

        self::assertCount(1, $summary->recentOrders);
        self::assertSame('<p>before</p>', $summary->sectionParts['before_orders_table']);
    }
}
