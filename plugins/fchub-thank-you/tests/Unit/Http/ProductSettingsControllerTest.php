<?php

declare(strict_types=1);

namespace FchubThankYou\Tests\Unit\Http;

use FchubThankYou\Domain\Enums\RedirectType;
use FchubThankYou\Domain\ValueObjects\RedirectSettings;
use FchubThankYou\Http\Controllers\ProductSettingsController;
use FchubThankYou\Support\ProductMetaStore;
use PHPUnit\Framework\TestCase;

final class ProductSettingsControllerTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_ty_post_statuses'], $GLOBALS['fchub_ty_cap_callback']);
    }

    public function testShowAndSaveWithholdPrivateTargetMetadataWithoutReadPostCap(): void
    {
        $GLOBALS['fchub_ty_post_statuses'] = [55 => 'private'];
        $GLOBALS['fchub_ty_cap_callback']  = static fn (string $cap, mixed ...$args): bool => false;

        $store = $this->createStub(ProductMetaStore::class);
        $store->method('find')->willReturn(
            new RedirectSettings(enabled: true, type: RedirectType::Page, targetId: 55),
        );

        $controller = new ProductSettingsController($store);

        $showReq = new \WP_REST_Request();
        $showReq->set_param('id', 10);
        $showData = $controller->show($showReq)->get_data();
        self::assertSame('', $showData['target_label']);
        self::assertSame('', $showData['target_permalink']);

        $saveReq = new \WP_REST_Request();
        $saveReq->set_param('id', 10);
        $saveReq->set_param('enabled', true);
        $saveReq->set_param('type', 'page');
        $saveReq->set_param('target_id', 55);
        $saveData = $controller->save($saveReq)->get_data();
        self::assertSame('', $saveData['target_label']);
        self::assertSame('', $saveData['target_permalink']);
    }

    public function testShowAndSaveExposeTargetMetadataWhenPublishedOrReadable(): void
    {
        $GLOBALS['fchub_ty_post_statuses'] = [55 => 'private', 56 => 'publish'];
        $GLOBALS['fchub_ty_cap_callback']  = static fn (string $cap, mixed ...$args): bool =>
            $cap === 'read_post' && ($args[0] ?? null) === 55;

        $store = $this->createStub(ProductMetaStore::class);
        $store->method('find')->willReturn(
            new RedirectSettings(enabled: true, type: RedirectType::Page, targetId: 55),
        );

        $controller = new ProductSettingsController($store);

        $showReq = new \WP_REST_Request();
        $showReq->set_param('id', 10);
        $showData = $controller->show($showReq)->get_data();
        self::assertSame('Post Title 55', $showData['target_label']);
        self::assertSame('http://localhost/?p=55', $showData['target_permalink']);

        // Published post is exposed even without read_post cap
        $GLOBALS['fchub_ty_cap_callback'] = static fn (string $cap): bool => false;
        $saveReq = new \WP_REST_Request();
        $saveReq->set_param('id', 10);
        $saveReq->set_param('enabled', true);
        $saveReq->set_param('type', 'page');
        $saveReq->set_param('target_id', 56);
        $saveData = $controller->save($saveReq)->get_data();
        self::assertSame('Post Title 56', $saveData['target_label']);
        self::assertSame('http://localhost/?p=56', $saveData['target_permalink']);
    }
}
