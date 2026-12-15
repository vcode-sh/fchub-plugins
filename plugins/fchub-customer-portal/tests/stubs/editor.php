<?php

declare(strict_types=1);

function add_filter($hook, $callback, $priority = 10, $acceptedArgs = 1): bool
{
    $GLOBALS['fchub_cp_test_filters'][$hook][] = $callback;
    $GLOBALS['fchub_cp_test_filter_registration'][$hook][] = [$priority, $acceptedArgs];
    return true;
}

function remove_filter($hook, $callback, $priority = 10): bool
{
    foreach ($GLOBALS['fchub_cp_test_filters'][$hook] ?? [] as $key => $registered) {
        if ($registered === $callback) {
            unset($GLOBALS['fchub_cp_test_filters'][$hook][$key]);
            return true;
        }
    }
    return false;
}

function register_rest_route($namespace, $route, $args = [], $override = false): bool
{
    $GLOBALS['fchub_cp_test_rest_routes'][$namespace . $route] = $args;
    return true;
}

class WP_REST_Request
{
    private array $params = [];
    public function __construct(private string $method = 'GET', private string $route = '') {}
    public function get_param(string $key): mixed { return $this->params[$key] ?? null; }
    public function set_param(string $key, mixed $value): void { $this->params[$key] = $value; }
    public function get_method(): string { return $this->method; }
    public function get_route(): string { return $this->route; }
}

class WP_REST_Block_Renderer_Controller
{
    public int $calls = 0;
    public function __construct(private Closure $render) {}
    public function get_item(WP_REST_Request $request): mixed
    {
        $this->calls++;
        return ($this->render)($request);
    }
}
