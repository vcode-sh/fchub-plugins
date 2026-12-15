<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Unit\Navigation;

use FChubCustomerPortal\Domain\Data\CustomerIdentity;
use FChubCustomerPortal\Domain\PortalContext;
use FChubCustomerPortal\Domain\PortalLocation;
use FChubCustomerPortal\Domain\PortalRoute;
use FChubCustomerPortal\Domain\RouteContext;
use FChubCustomerPortal\Domain\View;
use FChubCustomerPortal\FluentCart\PortalGate;
use FChubCustomerPortal\Navigation\NavItems;
use PHPUnit\Framework\TestCase;

final class NavItemsTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($GLOBALS['fchub_cp_test_filters']);
    }

    public function testCustomerFlagsAndCatalogueHaveSeparatePurposes(): void
    {
        $service = new NavItems(new PortalGate('2.3.1'));
        $context = $this->context(false);
        self::assertSame(['dashboard', 'purchase-history', 'downloads', 'profile'], array_column($service->forCustomer($context), 'key'));
        $catalogue = $service->catalogue($context);
        self::assertSame(['dashboard', 'purchase-history', 'subscriptions', 'licenses', 'downloads', 'reviews', 'profile'], array_column($catalogue, 'key'));
        self::assertSame(['Dashboard', 'Purchase History', 'Subscription Plans', 'Licenses', 'Downloads', 'My Reviews', 'Profile'], array_column($catalogue, 'label'));
        self::assertSame('https://example.test/account/', $catalogue[0]->url);
        self::assertSame('https://example.test/account/purchase-history', $catalogue[1]->url);
        self::assertSame(array_column($catalogue, 'key'), array_column($service->forCustomer($this->context(true)), 'key'));
    }

    public function testEachRuntimeFlagOwnsOnlyItsDestination(): void
    {
        $service = new NavItems(new PortalGate('2.3.1'));
        $base = $this->context(false);
        foreach (['subscriptions', 'licenses', 'reviews'] as $enabled) {
            $context = new PortalContext(
                $base->location,
                new CustomerIdentity('Member', 'member@example.test', '', $enabled === 'subscriptions'),
                new RouteContext($enabled === 'licenses', $enabled === 'reviews', false, []),
            );
            $keys = array_column($service->forCustomer($context), 'key');
            foreach (['subscriptions', 'licenses', 'reviews'] as $key) {
                self::assertSame($key === $enabled, in_array($key, $keys, true));
            }
        }
    }

    public function testExtensionsPrecedePresentationSettingsWithoutChangingRouting(): void
    {
        $GLOBALS['fchub_cp_test_filters']['fluent_cart/global_customer_menu_items'][] = static function (array $items, array $args): array {
            self::assertSame('https://example.test/account/', $args['base_url']);
            $support = [
                'support' => ['label' => 'Support', 'link' => 'https://help.example.test/', 'icon_svg' => '<svg></svg>', 'icon_url' => 'https://example.test/icon.png', 'css_class' => 'support-link'],
            ];
            return array_slice($items, 0, 1, true) + $support + array_slice($items, 1, null, true)
                + ['new' => ['label' => 'New extension', 'link' => 'https://example.test/new']];
        };
        $service = new NavItems(new PortalGate('2.3.1'));
        $context = $this->context(true);
        $filtered = $service->forCustomer($context);
        self::assertSame('support', $filtered[1]->key);
        $sections = [
            ['key' => 'support', 'label' => ' Help '],
            ['key' => 'support', 'visible' => false],
            ['key' => 'profile', 'visible' => false],
            ['key' => 'unknown'],
            'invalid',
            ['key' => 'dashboard', 'label' => '   ', 'visible' => 0],
        ];
        $items = $service->forCustomer($context, $sections);
        self::assertSame(['support', 'dashboard', 'purchase-history', 'subscriptions', 'licenses', 'downloads', 'reviews', 'new'], array_column($items, 'key'));
        self::assertSame('Help', $items[0]->label);
        self::assertSame('Dashboard', $items[1]->label);
        self::assertSame('https://help.example.test/', $items[0]->url);
        self::assertSame('<svg></svg>', $items[0]->iconHtml);
        self::assertSame('https://example.test/icon.png', $items[0]->iconUrl);
        self::assertSame('support-link', $items[0]->cssClass);
        self::assertSame(array_column($filtered, 'key'), array_column($service->catalogue($context), 'key'));
        self::assertSame(View::Profile, PortalRoute::resolve('profile', [], $context->routing)->view);
    }

    private function context(bool $enabled): PortalContext
    {
        return new PortalContext(
            new PortalLocation(42, 'https://example.test/account/', 'https://example.test/shop', '', true),
            new CustomerIdentity('Member', 'member@example.test', '', $enabled),
            new RouteContext($enabled, $enabled, false, []),
        );
    }
}
