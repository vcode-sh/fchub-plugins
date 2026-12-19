<?php

declare(strict_types=1);

namespace FChubMultiCurrency\Integration;

use FChubMultiCurrency\Domain\Services\CurrencyContextService;
use FChubMultiCurrency\Storage\OptionStore;
use FChubMultiCurrency\Support\Hooks;
use FluentCart\Api\CurrencySettings;
use FluentCart\App\Models\Order;

defined('ABSPATH') || exit;

/**
 * Implements the public price helpers against FluentCart's cent-based money contract.
 *
 * These are the one place the plugin still renders a converted price on the server,
 * and they resolve the caller's own request. Output must therefore never reach a
 * shared full-page cache: the first visitor's currency would be served to everyone
 * after them. Everything the storefront renders is base-currency markup the browser
 * converts, precisely so a cached document names nobody; a theme calling these into
 * a cacheable template opts back out of that.
 */
final class PublicPriceApi
{
    private const MAX_CACHE_ENTRIES = 200;

    /** @var array<string, Order|false> */
    private static array $orderCache = [];

    public static function resetOrderCache(): void
    {
        self::$orderCache = [];
    }

    public static function formatPrice(float $basePrice): string
    {
        if (!defined('FLUENTCART_VERSION')) {
            return (string) $basePrice;
        }
        if (!Hooks::isEnabled()) {
            return CurrencySettings::getPriceHtml($basePrice);
        }

        $optionStore = new OptionStore();
        $context = CurrencyContextService::getResolved();
        if ($context === null) {
            $context = CurrencyContextService::forVisitor($optionStore)->resolve();
        }
        if ($context->isBaseDisplay) {
            return CurrencySettings::getPriceHtml($basePrice);
        }

        return DisplayPriceFormatter::format(
            $basePrice,
            $context->rate->rate,
            $context->displayCurrency->code,
            $optionStore,
        );
    }

    public static function getOrderDisplayCurrency(int $orderId): ?string
    {
        if (!defined('FLUENTCART_VERSION')) {
            return null;
        }

        $order = self::findOrder($orderId);
        if ($order === null) {
            return null;
        }

        $currency = $order->getMeta('_fchub_mc_display_currency');
        if (!$currency) {
            return null;
        }

        // captureAtCheckout() stores the base code with no rate as a "checkout
        // ran" sentinel on base-display orders. A code equal to the order's own
        // charge currency is that bookkeeping, not multicurrency data.
        $currency = (string) $currency;

        return $currency === (string) ($order->currency ?? '') ? null : $currency;
    }

    public static function formatOrderPrice(float $basePrice, int $orderId): string
    {
        if (!defined('FLUENTCART_VERSION')) {
            return (string) $basePrice;
        }

        $order = self::findOrder($orderId);
        if ($order === null) {
            return CurrencySettings::getPriceHtml($basePrice);
        }

        $displayCurrency = $order->getMeta('_fchub_mc_display_currency');
        $rate = $order->getMeta('_fchub_mc_rate');
        if (!$displayCurrency || !$rate) {
            return CurrencySettings::getPriceHtml($basePrice);
        }

        return DisplayPriceFormatter::format(
            $basePrice,
            (string) $rate,
            (string) $displayCurrency,
            new OptionStore(),
        );
    }

    private static function findOrder(int $orderId): ?Order
    {
        $blogId = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 0;
        $cacheKey = $blogId . ':' . $orderId;

        if (array_key_exists($cacheKey, self::$orderCache)) {
            $cached = self::$orderCache[$cacheKey];
            return $cached === false ? null : $cached;
        }

        if (count(self::$orderCache) >= self::MAX_CACHE_ENTRIES) {
            unset(self::$orderCache[array_key_first(self::$orderCache)]);
        }

        /** @var Order|null $order */
        $order = Order::query()->find($orderId);
        self::$orderCache[$cacheKey] = $order ?? false;

        return $order;
    }
}
