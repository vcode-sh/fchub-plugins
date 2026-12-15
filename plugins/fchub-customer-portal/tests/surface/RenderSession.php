<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Surface;

use FluentCart\Api\StoreSettings;
use FluentCart\App\Services\TemplateService;
use RuntimeException;

/** Changes only request-local state; the configured owner page remains untouched. */
final class RenderSession
{
    private array $saved;
    private array $filters;
    private string $ownerSnapshot;
    public readonly string $baseUrl;
    public readonly int $pageId;

    public function __construct()
    {
        $this->saved = [];
        foreach (['wp_query', 'wp_the_query', 'post', 'wp', '_GET', '_SERVER'] as $key) {
            $this->saved[$key] = [$GLOBALS[$key] ?? null, array_key_exists($key, $GLOBALS)];
        }
        $this->filters = [];
        foreach ($GLOBALS['wp_filter'] as $key => $filter) {
            $this->filters[$key] = clone $filter;
        }
        $this->pageId = (int) (new StoreSettings())->getCustomerProfilePageId();
        $this->baseUrl = TemplateService::getCustomerProfileUrl('/');
        if ($this->pageId < 1 || $this->baseUrl === '') {
            throw new RuntimeException('Surface contracts require an already configured customer profile page.');
        }
        $this->ownerSnapshot = $this->snapshot();
    }

    public function route(string $path = '', array $query = [], bool $configured = true): void
    {
        $wpQuery = new \WP_Query();
        $wpQuery->queried_object_id = $configured ? $this->pageId : 0;
        $wpQuery->queried_object = $configured ? get_post($this->pageId) : null;
        $wpQuery->is_page = $configured;
        $wpQuery->is_singular = $configured;
        $GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = $wpQuery;
        $GLOBALS['post'] = $wpQuery->queried_object;
        $GLOBALS['wp'] = clone $this->saved['wp'][0];
        $uri = rtrim((string) parse_url($this->baseUrl, PHP_URL_PATH), '/') . '/' . ltrim($path, '/');
        $_SERVER['REQUEST_URI'] = $uri;
        $GLOBALS['wp']->request = trim($uri, '/');
        $_GET = $query;
    }

    public function render(array $attributes = [], string $children = ''): string
    {
        return do_blocks('<!-- wp:fchub-customer-portal/dashboard ' . wp_json_encode((object) $attributes) . ' -->'
            . $children . '<!-- /wp:fchub-customer-portal/dashboard -->');
    }

    public function restore(): void
    {
        foreach ($this->saved as $key => [$value, $exists]) {
            if ($exists) {
                $GLOBALS[$key] = $value;
            } else {
                unset($GLOBALS[$key]);
            }
        }
        $GLOBALS['wp_filter'] = $this->filters;
        if ($this->ownerSnapshot !== $this->snapshot()) {
            throw new RuntimeException('Owner page, store/module settings or theme options changed during acceptance.');
        }
    }

    private function snapshot(): string
    {
        global $wpdb;
        $page = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->posts} WHERE ID = %d", $this->pageId), ARRAY_A);
        $options = $wpdb->get_results("SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN "
            . "('fluent_cart_store_settings', 'fluent_cart_modules_settings', 'stylesheet', 'template', 'current_theme') ORDER BY option_name", ARRAY_A);
        return hash('sha256', serialize([$page, $options]));
    }
}
