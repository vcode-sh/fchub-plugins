<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\FluentCart;

use FChubCustomerPortal\Domain\Data\PortalDataError;
use FChubCustomerPortal\FluentCart\PortalApi;
use FChubCustomerPortal\FluentCart\RestResult;
use FChubCustomerPortal\Tests\Support\ApiFixtures;
use FChubCustomerPortal\Tests\Support\FakeTransport;
use PHPUnit\Framework\TestCase;

final class PortalApiTest extends TestCase
{
    public function testEveryListCallSendsTheCompleteParameterSet(): void
    {
        // FluentCart merges params across internal calls, so an omitted key inherits the previous call's value.
        $transport = new FakeTransport([
            'orders' => new RestResult(200, ApiFixtures::orders()),
            'subscriptions' => new RestResult(200, ApiFixtures::subscriptions()),
            'downloads' => new RestResult(200, ApiFixtures::downloads()),
        ]);
        $api = new PortalApi($transport);

        $api->orders(2, 'inv');
        $api->orders(1, '');
        $api->subscriptions(3);
        $api->downloads(1);

        self::assertSame([
            ['orders', ['page' => 2, 'per_page' => 10, 'search' => 'inv']],
            ['orders', ['page' => 1, 'per_page' => 10, 'search' => '']],
            ['subscriptions', ['page' => 3, 'per_page' => 10]],
            ['downloads', ['page' => 1, 'per_page' => 10]],
        ], $transport->calls);
    }

    public function testLicensesAndSectionsUseCompleteQueries(): void
    {
        $transport = new FakeTransport([
            'licenses' => new RestResult(200, ['licenses' => ['data' => [], 'total' => 0]]),
            'sections' => new RestResult(200, ['sections' => []]),
        ]);
        $api = new PortalApi($transport);
        self::assertSame([], $api->licenses(2)->items);
        self::assertFalse($api->hasProfileSections());
        self::assertSame([
            ['licenses', ['page' => 2, 'per_page' => 10]],
            ['sections', ['filter' => 'profile_sections']],
        ], $transport->calls);
    }

    public function testNormalLicenseBodyStillRequiresPagination(): void
    {
        $api = new PortalApi(new FakeTransport([
            'licenses' => new RestResult(200, ['licenses' => ['data' => [ApiFixtures::licenseRow()], 'total' => 1]]),
        ]));
        $this->expectException(PortalDataError::class);
        $api->licenses(1);
    }

    public function testLicenseRowsAndFormattedSectionsHydrate(): void
    {
        $api = new PortalApi(new FakeTransport([
            'licenses' => new RestResult(200, ['licenses' => [
                'data' => [ApiFixtures::licenseRow()], 'total' => 1, 'current_page' => 1, 'last_page' => 1,
            ]]),
            'sections' => new RestResult(200, ['sections' => [['key' => 'cards', 'type' => 'vue-template']]]),
        ]));
        self::assertSame('cp-license', $api->licenses(1)->items[0]->key);
        self::assertTrue($api->hasProfileSections());
    }

    public function testMissingSectionsAreRejected(): void
    {
        $api = new PortalApi(new FakeTransport(['sections' => new RestResult(200, [])]));
        $this->expectException(PortalDataError::class);
        $api->hasProfileSections();
    }

    public function testMalformedEmptyLicensePaginationIsNotNormalised(): void
    {
        $api = new PortalApi(new FakeTransport(['licenses' => new RestResult(200, ['licenses' => [
            'data' => [], 'total' => 0, 'current_page' => 'broken', 'last_page' => 1,
        ]])]));
        $this->expectException(PortalDataError::class);
        $api->licenses(1);
    }

    public function testMalformedSectionsAreRejected(): void
    {
        $api = new PortalApi(new FakeTransport(['sections' => new RestResult(200, ['sections' => 'broken'])]));
        $this->expectException(PortalDataError::class);
        $api->hasProfileSections();
    }

    public function testDetailNotOwnedIsNullNotAnError(): void
    {
        $api = new PortalApi(new FakeTransport([
            'orders/nope' => new RestResult(422, ['message' => 'Order not found']),
            'subscriptions/nope' => new RestResult(404, ['message' => 'Not found']),
        ]));

        self::assertNull($api->order('nope'));
        self::assertNull($api->subscription('nope'));
    }

    public function testDetailHydratesWithSectionParts(): void
    {
        $api = new PortalApi(new FakeTransport(['orders/ord-1' => new RestResult(200, ApiFixtures::order())]));

        $order = $api->order('ord-1');

        self::assertNotNull($order);
        self::assertSame('<div>addon</div>', $order->sectionParts['end_of_order']);
    }

    public function testServerErrorsBecomePortalDataErrors(): void
    {
        $api = new PortalApi(new FakeTransport(['profile' => new RestResult(500, ['message' => 'Boom'])]));

        $this->expectException(PortalDataError::class);
        $this->expectExceptionMessage('profile: HTTP 500 Boom');

        $api->profile();
    }

    public function testDetailServerErrorIsNotSwallowedAsNotFound(): void
    {
        $api = new PortalApi(new FakeTransport(['subscriptions/sub-1' => new RestResult(500, ['message' => 'Boom'])]));

        $this->expectException(PortalDataError::class);

        $api->subscription('sub-1');
    }

    public function testErrorWithoutMessageStillReports(): void
    {
        $api = new PortalApi(new FakeTransport(['' => new RestResult(403, null)]));

        $this->expectExceptionMessage('/: HTTP 403');

        $api->dashboard();
    }

    public function testEachReaderHydratesItsResponse(): void
    {
        $api = new PortalApi(new FakeTransport([
            '' => new RestResult(200, ApiFixtures::index()),
            'subscriptions/sub-1' => new RestResult(200, ApiFixtures::subscription()),
            'profile' => new RestResult(200, ApiFixtures::profile()),
        ]));

        self::assertCount(1, $api->dashboard()->recentOrders);
        self::assertSame('Pro plan', $api->subscription('sub-1')?->title);
        self::assertSame('jane@example.test', $api->profile()->email);
    }
}
