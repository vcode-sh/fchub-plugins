<?php

declare(strict_types=1);

$_SERVER['HTTPS'] = 'on';
require dirname(__DIR__) . '/contract-bootstrap.php';
require dirname(__DIR__) . '/surface/RenderSession.php';
require __DIR__ . '/AssetExport.php';

use FChubCustomerPortal\FluentCart\WpRestTransport;
use FChubCustomerPortal\Tests\Handoff\HandoffAssets;
use FChubCustomerPortal\Tests\Contract\ContractFixture;
use FChubCustomerPortal\Tests\Contract\MutationGuard;
use FChubCustomerPortal\Tests\Surface\RenderSession;
use FluentCart\Api\Resource\CustomerResource;
use FluentCart\Api\StoreSettings;
use FluentCart\App\Services\TemplateService;

$pageUrl = TemplateService::getCustomerProfileUrl();
$actualSlug = trim(str_replace(home_url('/'), '', $pageUrl), '/');
if ($actualSlug !== (new StoreSettings())->getCustomerDashboardPageSlug()) {
    throw new RuntimeException('Dashboard slug mismatch; owner settings must not be repaired by acceptance.');
}
$guard = new MutationGuard();
$fixture = $session = null;
$ownerUnchanged = false;
try {
    $fixture = new ContractFixture(false, false, true);
    $session = new RenderSession();
    // Native read links may instantiate encryption; keep its missing-key initialisation request-local.
    add_filter('pre_option_fluent-cart_enc_key', static fn (): string => base64_encode('handoff-test-key'));
    wp_set_current_user($fixture->userId);
    CustomerResource::resetCurrentCustomerRuntimeCache();
    add_filter('get_avatar_url', static fn (): string => '');
    add_filter('fluent_cart/customer_portal/custom_endpoints', static fn (): array => [
        'handoff-extension' => ['render_callback' => static function (): void {
            echo '<p id="handoff-custom">Custom backend extension</p>';
        }],
    ]);
    add_filter('fluent_cart/global_customer_menu_items', static function (array $items) use ($session): array {
        $items['handoff-extension'] = ['label' => 'Handoff extension', 'link' => $session->baseUrl . 'handoff-extension'];
        return $items;
    });
    $assets = new HandoffAssets();
    $modules = clone wp_script_modules();
    $interactive = clone wp_interactivity();
    $scripts = clone wp_scripts();
    $styles = clone wp_styles();
    $reset = static function () use ($modules, $interactive, $scripts, $styles): void {
        $GLOBALS['wp_scripts'] = clone $scripts;
        $GLOBALS['wp_styles'] = clone $styles;
        $GLOBALS['wp_script_modules'] = clone $modules;
        $previous = wp_interactivity();
        remove_filter('script_module_data_@wordpress/interactivity', [$previous, 'filter_script_module_interactivity_data']);
        remove_filter('script_module_data_@wordpress/interactivity-router', [$previous, 'filter_script_module_interactivity_router_data']);
        remove_filter('wp_script_attributes', [$previous, 'add_load_on_client_navigation_attribute_to_script_modules']);
        $GLOBALS['wp_interactivity'] = clone $interactive;
        wp_interactivity()->add_hooks();
    };
    $print = static function (): string {
        ob_start();
        wp_print_styles();
        \FluentCart\App\Services\Theme\FrontendTheme::printColors();
        wp_script_modules()->print_import_map();
        wp_scripts()->do_head_items();
        wp_scripts()->do_footer_items();
        wp_script_modules()->print_enqueued_script_modules();
        wp_script_modules()->print_script_module_data();
        return (string) ob_get_clean();
    };
    $document = static function (string $body, string $bootstrap): string {
        $css = wp_get_global_stylesheet() . "\n" . wp_style_engine_get_stylesheet_from_context('block-supports');
        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Handoff acceptance</title><style>'
            . $css . '</style></head><body class="' . esc_attr(implode(' ', get_body_class())) . '"><div id="outside-sentinel" class="fluent-cart-customer-profile-app">Outside scope</div>'
            . $body . $bootstrap . '</body></html>';
    };
    $documents = [];
    foreach (['ownedSubscriptions' => 'subscriptions', 'ownedOrder' => 'order/' . $fixture->orderUuid,
        'custom' => 'handoff-extension'] as $key => $path) {
        $reset();
        $session->route($path);
        $body = $session->render();
        $bootstrap = $print();
        $assets->printed($bootstrap);
        $documents[$key] = $document($body, $bootstrap);
        if (str_contains($bootstrap, 'fluentcart-customer-js') || str_contains($bootstrap, 'fchub-cp-fluentcart-bridge')) {
            throw new RuntimeException('Native registry leaked into owned document.');
        }
    }
    add_filter('fluent_cart/customer_portal/profile_sections', static fn (): array => [
        'handoff-note' => ['component' => '<template><p id="handoff-profile-section">Request-local profile section</p></template>'],
    ]);
    $ownedModule = wp_script_modules()->get_registered('fchub-cp-dashboard-view');
    foreach (['requests.js', 'navigation.js'] as $file) {
        $assets->add(dirname($ownedModule['src']) . '/' . $file);
    }
    $reset();
    $enqueueCount = 0;
    add_action('fluent_cart/customer_dashboard/enqueue_assets', static function () use (&$enqueueCount): void {
        $enqueueCount++;
    });
    $managePath = 'subscription/' . $fixture->subscriptionUuid;
    $session->route($managePath, ['fcp' => 'manage']);
    $_SERVER['REQUEST_URI'] .= '?fcp=manage';
    $body = $session->render();
    $bootstrap = $print();
    $assets->printed($bootstrap);
    $native = $assets->native();
    foreach (['wp-hooks-js', 'fchub-cp-fluentcart-bridge-js', 'fluentcart-customer-js-js'] as $id) {
        if (!str_contains($bootstrap, 'id="' . $id . '"')) {
            throw new RuntimeException('Missing printed bootstrap: ' . $id);
        }
    }
    if (!(strpos($bootstrap, 'id="wp-hooks-js"') < strpos($bootstrap, 'id="fchub-cp-fluentcart-bridge-js"')
        && strpos($bootstrap, 'id="fchub-cp-fluentcart-bridge-js"') < strpos($bootstrap, 'id="fluentcart-customer-js-js"'))) {
        throw new RuntimeException('Native bootstrap dependency order is wrong.');
    }
    if (!str_contains($bootstrap, 'fluentcart_customer_profile_vars') || !str_contains($bootstrap, 'fluentCartRestVars')
        || str_contains($bootstrap, 'wp-script-module-data-@wordpress/interactivity')) {
        throw new RuntimeException('Native document localisations or router isolation failed.');
    }
    $documents['nativeManage'] = $document($body, $bootstrap);
    $attributes = ['style' => ['color' => ['text' => '#243746', 'background' => '#f1eee6'],
        'elements' => ['button' => ['color' => ['background' => '#6142a4', 'text' => '#ffffff']]],
        'border' => ['radius' => ['topLeft' => '3px', 'topRight' => '7px', 'bottomRight' => '11px', 'bottomLeft' => '15px']]]];
    $session->route($managePath, ['fcp' => 'manage']);
    $_SERVER['REQUEST_URI'] .= '?fcp=manage';
    $documents['nativeExplicit'] = $document($session->render($attributes), $bootstrap);
    $session->route('profile');
    $documents['nativeProfile'] = $document($session->render(), $bootstrap);
    $documents['nativeProfileExplicit'] = $document($session->render($attributes), $bootstrap);
    $profile = (new WpRestTransport())->get('profile', []);
    $sections = (new WpRestTransport())->get('sections', ['filter' => 'profile_sections']);
    if ($profile->status !== 200 || $sections->status !== 200) {
        throw new RuntimeException('Native profile capture failed.');
    }
    $response = (new WpRestTransport())->get('subscriptions/' . $fixture->subscriptionUuid, []);
    if ($response->status !== 200 || $enqueueCount !== 1 || $guard->blocked !== []) {
        throw new RuntimeException('Native response/enqueue/side-effect contract failed: ' . wp_json_encode([$response->status, $enqueueCount, $guard->blocked]));
    }
    $result = ['documents' => $documents, 'assets' => $assets->assets, 'baseUrl' => $session->baseUrl,
        'subscriptionUuid' => $fixture->subscriptionUuid, 'orderUuid' => $fixture->orderUuid,
        'nonce' => wp_create_nonce('wp_rest'),
        'native' => $native + ['runtimeVersion' => FLUENTCART_VERSION, 'assetHashes' => $assets->hashes,
            'enqueueCount' => $enqueueCount, 'missingCssAssets' => $assets->missingCssAssets],
        'runtime' => ['php' => PHP_VERSION, 'wordpress' => $GLOBALS['wp_version']],
        'responses' => ['subscription' => ['status' => $response->status, 'body' => $response->body],
            'profile' => ['status' => $profile->status, 'body' => $profile->body],
            'sections' => ['status' => $sections->status, 'body' => $sections->body]]];
} finally {
    try {
        try {
            $session?->restore();
            $ownerUnchanged = $session !== null;
        } finally {
            $fixture?->cleanup();
        }
    } finally {
        $blocked = $guard->blocked;
        $guard->restore();
    }
}
$result['cleanup'] = ['transaction' => (string) $GLOBALS['wpdb']->get_var('SELECT @@in_transaction'),
    'rolledBack' => true, 'fixtureRowsAbsent' => true, 'ownerPageSettingsThemeUnchanged' => $ownerUnchanged,
    'guardEscapes' => $blocked];
echo wp_json_encode($result, JSON_THROW_ON_ERROR);
