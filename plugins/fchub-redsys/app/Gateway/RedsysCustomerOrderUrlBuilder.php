<?php

declare(strict_types=1);

namespace FChubRedsys\Gateway;

use FChubRedsys\Support\ObjectAccess;

final class RedsysCustomerOrderUrlBuilder
{
    public function build(object $order): ?string
    {
        if (method_exists($order, 'getViewUrl')) {
            $url = trim((string) $order->getViewUrl('customer'));

            if ($url !== '') {
                return $url;
            }
        }

        $orderHash = trim(ObjectAccess::getString($order, 'uuid'));

        if ($orderHash === '') {
            return null;
        }

        $path = '/account/order/' . rawurlencode($orderHash) . '/';

        return function_exists('home_url') ? home_url($path) : site_url($path);
    }
}
