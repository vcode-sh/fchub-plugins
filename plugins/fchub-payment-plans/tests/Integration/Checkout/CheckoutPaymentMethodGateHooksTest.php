<?php

declare(strict_types=1);

namespace FChubPaymentPlans\Tests\Integration\Checkout;

use FChubPaymentPlans\FluentCart\CheckoutPaymentMethodGateHooks;
use FChubPaymentPlans\Tests\Support\PluginTestCase;

final class CheckoutPaymentMethodGateHooksTest extends PluginTestCase
{
    public function testPreferAutoProjectedCartKeepsOfflineGatewayVisibleAndRestoresCartProjection(): void
    {
        $hooks = new CheckoutPaymentMethodGateHooks();
        $hooks->register();

        // Simulate FluentCart's SubscriptionGatewayGate at priority 10 stripping non-subscription gateways.
        add_filter('fluent_cart/checkout_active_payment_methods', static function (array $methods, array $data): array {
            $cart = $data['cart'] ?? null;
            if (! is_object($cart) || ! method_exists($cart, 'hasSubscription') || ! $cart->hasSubscription()) {
                return $methods;
            }

            return array_values(array_filter(
                $methods,
                static fn (object $gateway): bool => method_exists($gateway, 'has') && $gateway->has('subscriptions'),
            ));
        }, 10, 2);

        $offline = $this->gateway('offline_payment', false);
        $redsys = $this->gateway('redsys', true);
        $cart = $this->makeCart('prefer_auto', true, 'onetime');

        $filtered = apply_filters('fluent_cart/checkout_active_payment_methods', [$offline, $redsys], [
            'cart' => $cart,
        ]);

        self::assertCount(2, $filtered);
        self::assertSame(['offline_payment', 'redsys'], array_map(static fn (object $g): string => $g->route, $filtered));

        // Cart remains projected as native subscription in memory after filtering completes.
        self::assertTrue($cart->hasSubscription());
        self::assertSame('subscription', $cart->cart_data[0]['other_info']['payment_type']);
        self::assertSame(0, $cart->saveCount);
    }

    public function testRequireAutoProjectedCartStillAppliesSubscriptionGatewayGate(): void
    {
        $hooks = new CheckoutPaymentMethodGateHooks();
        $hooks->register();

        add_filter('fluent_cart/checkout_active_payment_methods', static function (array $methods, array $data): array {
            $cart = $data['cart'] ?? null;
            if (! is_object($cart) || ! method_exists($cart, 'hasSubscription') || ! $cart->hasSubscription()) {
                return $methods;
            }

            return array_values(array_filter(
                $methods,
                static fn (object $gateway): bool => method_exists($gateway, 'has') && $gateway->has('subscriptions'),
            ));
        }, 10, 2);

        $offline = $this->gateway('offline_payment', false);
        $redsys = $this->gateway('redsys', true);
        $cart = $this->makeCart('require_auto', true, 'onetime');

        $filtered = apply_filters('fluent_cart/checkout_active_payment_methods', [$offline, $redsys], [
            'cart' => $cart,
        ]);

        self::assertCount(1, $filtered);
        self::assertSame('redsys', $filtered[0]->route);
        self::assertTrue($cart->hasSubscription());
    }

    public function testNativeNonProjectedSubscriptionCartRemainsSubjectToSubscriptionGatewayGate(): void
    {
        $hooks = new CheckoutPaymentMethodGateHooks();
        $hooks->register();

        add_filter('fluent_cart/checkout_active_payment_methods', static function (array $methods, array $data): array {
            $cart = $data['cart'] ?? null;
            if (! is_object($cart) || ! method_exists($cart, 'hasSubscription') || ! $cart->hasSubscription()) {
                return $methods;
            }

            return array_values(array_filter(
                $methods,
                static fn (object $gateway): bool => method_exists($gateway, 'has') && $gateway->has('subscriptions'),
            ));
        }, 10, 2);

        $offline = $this->gateway('offline_payment', false);
        $redsys = $this->gateway('redsys', true);
        $cart = $this->makeCart('prefer_auto', false, 'subscription');

        $filtered = apply_filters('fluent_cart/checkout_active_payment_methods', [$offline, $redsys], [
            'cart' => $cart,
        ]);

        self::assertCount(1, $filtered);
        self::assertSame('redsys', $filtered[0]->route);
    }

    private function gateway(string $route, bool $supportsSubscriptions): object
    {
        return new class ($route, $supportsSubscriptions) {
            public function __construct(
                public string $route,
                private bool $supportsSubscriptions,
            ) {
            }

            public function has(string $feature): bool
            {
                return $feature === 'subscriptions' && $this->supportsSubscriptions;
            }
        };
    }

    private function makeCart(string $collectionMode, bool $projected, string $originalPaymentType): object
    {
        $otherInfo = [
            'payment_type' => 'subscription',
        ];

        if ($projected) {
            $otherInfo['fchub_payment_plan_projected'] = 'yes';
            $otherInfo['fchub_payment_plan_original_payment_type'] = $originalPaymentType;
            $otherInfo['fchub_payment_plan'] = [
                'collection_mode' => $collectionMode,
            ];
        }

        return new class ($collectionMode, $otherInfo) {
            /** @var list<array<string, mixed>> */
            public array $cart_data;

            /** @var array<string, mixed> */
            public array $checkout_data;

            public int $saveCount = 0;

            /**
             * @param array<string, mixed> $otherInfo
             */
            public function __construct(string $collectionMode, array $otherInfo)
            {
                $this->cart_data = [[
                    'post_id' => 2015,
                    'object_id' => 1531,
                    'payment_type' => 'subscription',
                    'other_info' => $otherInfo,
                ]];
                $this->checkout_data = [
                    'fchub_payment_plan' => [
                        'collection_mode' => $collectionMode,
                    ],
                ];
            }

            public function hasSubscription(): bool
            {
                foreach ($this->cart_data as $item) {
                    if (($item['other_info']['payment_type'] ?? '') === 'subscription') {
                        return true;
                    }
                }

                return false;
            }

            public function save(): void
            {
                $this->saveCount++;
            }
        };
    }
}
