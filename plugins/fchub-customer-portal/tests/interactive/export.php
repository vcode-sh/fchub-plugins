<?php

declare(strict_types=1);

$_SERVER['HTTPS'] = 'on';
require dirname(__DIR__) . '/contract-bootstrap.php';
require dirname(__DIR__) . '/surface/RenderSession.php';

use FChubCustomerPortal\Tests\Contract\ContractFixture;
use FChubCustomerPortal\Tests\Surface\RenderSession;
use FluentCart\Api\Resource\CustomerResource;

$fixture = new ContractFixture(false, false, true);
$session = null;
try {
    $session = new RenderSession();
    wp_set_current_user($fixture->userId);
    CustomerResource::resetCurrentCustomerRuntimeCache();
    global $wpdb;
    $customerId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}fct_customers WHERE user_id = %d", $fixture->userId));
    $wpdb->update($wpdb->prefix . 'fct_customer_addresses', ['meta' => wp_json_encode([
        'other_data' => ['company_name' => 'Browser Fixture Ltd', 'vat_number' => 'GB901234567',
            'legal_registration_id' => 'BROWSER-42'],
    ])], ['customer_id' => $customerId]);
    $address = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}fct_customer_addresses WHERE customer_id = %d AND type = 'billing'", $customerId), ARRAY_A);
    unset($address['id']);
    $address['is_primary'] = 0;
    $address['label'] = 'Secondary';
    $wpdb->insert($wpdb->prefix . 'fct_customer_addresses', $address);
    add_filter('fluent_cart/customer_portal/custom_endpoints', static fn () => [
        'browser-extension' => ['render_callback' => static function (): void { echo '<p>Native extension</p>'; }],
    ]);
    add_filter('fluent_cart/global_customer_menu_items', static function (array $items): array {
        $items['browser-extension'] = ['label' => 'Browser extension', 'link' => '/account/browser-extension'];
        return $items;
    });
    $documents = [];
    $moduleRegistry = clone wp_script_modules();
    $interactivity = clone wp_interactivity();
    foreach (['before', 'after', 'cancel'] as $variant) {
        if ($variant === 'after') {
            global $wpdb;
            $wpdb->update($wpdb->prefix . 'fct_customers', ['first_name' => 'Updated', 'last_name' => 'Browser'], ['user_id' => $fixture->userId]);
            $wpdb->update($wpdb->prefix . 'fct_subscriptions', ['status' => 'paused'], ['uuid' => $fixture->subscriptionUuid]);
            CustomerResource::resetCurrentCustomerRuntimeCache();
        }
        if ($variant === 'cancel') {
            $wpdb->update($wpdb->prefix . 'fct_subscriptions', ['status' => 'active', 'bill_times' => 0], ['uuid' => $fixture->subscriptionUuid]);
            CustomerResource::resetCurrentCustomerRuntimeCache();
        }
        foreach (['home' => '', 'orders' => 'purchase-history', 'detail' => 'order/' . $fixture->orderUuid,
            'profile' => 'profile', 'profile_query' => 'profile?fcp_page=2', 'orders_query' => 'purchase-history?fcp_search=Contract', 'subscriptions' => 'subscriptions', 'subscription' => 'subscription/' . $fixture->subscriptionUuid] as $name => $path) {
            $GLOBALS['wp_script_modules'] = clone $moduleRegistry;
            $previousApi = wp_interactivity();
            remove_filter('script_module_data_@wordpress/interactivity', [$previousApi, 'filter_script_module_interactivity_data']);
            remove_filter('script_module_data_@wordpress/interactivity-router', [$previousApi, 'filter_script_module_interactivity_router_data']);
            remove_filter('wp_script_attributes', [$previousApi, 'add_load_on_client_navigation_attribute_to_script_modules']);
            $GLOBALS['wp_interactivity'] = clone $interactivity;
            wp_interactivity()->add_hooks();
            $query = [];
            parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
            $session->route((string) parse_url($path, PHP_URL_PATH), $query);
            if ($query !== []) {
                $_SERVER['REQUEST_URI'] .= '?' . http_build_query($query);
            }
            $children = $name === 'home' ? '<!-- wp:paragraph --><p><a href="#native-fragment">Native fragment</a> <a href="https://example.invalid/">Saved external child</a></p><!-- /wp:paragraph -->' : '';
            $html = $session->render([], $children);
            ob_start();
            wp_script_modules()->print_import_map();
            wp_script_modules()->print_enqueued_script_modules();
            wp_script_modules()->print_script_module_data();
            $bootstrap = ob_get_clean();
            $documents[$variant][$name] = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Portal acceptance</title></head><body>' . $html . $bootstrap . '</body></html>';
        }
    }
    $assets = [];
    foreach (['interactivity', 'interactivity-router', 'a11y'] as $module) {
        $path = '/wp-includes/js/dist/script-modules/' . $module . '/index.min.js';
        $assets[$path] = file_get_contents(ABSPATH . ltrim($path, '/'));
    }
    $registered = wp_script_modules()->get_registered('fchub-cp-dashboard-view');
    $moduleUrl = $registered['src'];
    foreach (['view.js', 'requests.js', 'navigation.js'] as $file) {
        $assets[dirname((string) parse_url($moduleUrl, PHP_URL_PATH)) . '/' . $file] = file_get_contents(dirname(__DIR__, 2) . '/blocks/dashboard/' . $file);
    }
    $css = wp_get_global_stylesheet() . "\n" . wp_style_engine_get_stylesheet_from_context('block-supports')
        . "\n" . file_get_contents(dirname(__DIR__, 2) . '/blocks/dashboard/style.css');
    foreach ($documents as &$variantDocuments) {
        foreach ($variantDocuments as &$document) {
            $document = str_replace('</head>', '<style>' . $css . '</style></head>', $document);
        }
    }
    unset($variantDocuments, $document);
    $result = ['documents' => $documents, 'assets' => $assets, 'baseUrl' => $session->baseUrl,
        'orderUuid' => $fixture->orderUuid, 'subscriptionUuid' => $fixture->subscriptionUuid,
        'runtime' => $GLOBALS['wp_version'], 'variantMethod' => 'Direct synthetic SQL inside managed transaction; browser REST responses are stubs.'];
} finally {
    try { $session?->restore(); } finally { $fixture->cleanup(); }
}
$result['cleanup'] = ['transaction' => (string) $GLOBALS['wpdb']->get_var('SELECT @@in_transaction'), 'rolledBack' => true];
echo wp_json_encode($result, JSON_THROW_ON_ERROR);
