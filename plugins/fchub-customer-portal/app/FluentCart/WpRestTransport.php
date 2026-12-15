<?php

declare(strict_types=1);

namespace FChubCustomerPortal\FluentCart;

defined('ABSPATH') || exit;

/**
 * Dispatches in-process through rest_do_request(), so FluentCart's policy and response
 * filters (Paddle, Licensing) apply exactly as they do for the stock dashboard.
 */
final readonly class WpRestTransport implements RestTransport
{
    private const BASE = '/fluent-cart/v2/customer-profile';

    public function get(string $route, array $query): RestResult
    {
        $request = new \WP_REST_Request('GET', $route === '' ? self::BASE : self::BASE . '/' . $route);
        $request->set_query_params($query);

        $response = rest_do_request($request);

        // FluentCart returns models and collections; one JSON round trip yields plain arrays.
        $json = wp_json_encode($response->get_data());

        return new RestResult($response->get_status(), is_string($json) ? json_decode($json, true) : null);
    }
}
