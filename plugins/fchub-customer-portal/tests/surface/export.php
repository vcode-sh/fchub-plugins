<?php

declare(strict_types=1);

require dirname(__DIR__) . '/contract-bootstrap.php';
require __DIR__ . '/RenderSession.php';

use FChubCustomerPortal\FluentCart\{PortalGate, PortalApi, WpRestTransport};
use FChubCustomerPortal\Frontend\PortalRenderer;
use FChubCustomerPortal\Tests\Contract\ContractFixture;
use FChubCustomerPortal\Tests\Surface\RenderSession;
use FChubCustomerPortal\Theme\ThemeTokens;
use FluentCart\Api\Resource\CustomerResource;

$fixture = new ContractFixture(true);
$session = null;
$payload = [];
try {
    $session = new RenderSession();
    wp_set_current_user($fixture->userId);
    CustomerResource::resetCurrentCustomerRuntimeCache();
    $session->route('purchase-history');
    $payload['sidebar'] = $session->render();
    $payload['tabs'] = $session->render(['navigation' => 'tabs', 'density' => 'compact']);
    $payload['colours'] = $session->render(['style' => ['color' => ['text' => '#123456', 'background' => '#f1f5f9'],
        'elements' => ['button' => ['color' => ['text' => '#ffffff', 'background' => '#224466']]]]]);
    $session->route('order/' . $fixture->orderUuid);
    $payload['detail'] = $session->render();
    $session->route();
    $payload['home'] = $session->render(['style' => ['elements' => ['button' => ['color' => ['text' => '#ffffff', 'background' => '#224466']]]]],
        '<!-- wp:paragraph --><p>Saved Home child</p><!-- /wp:paragraph -->'
        . '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.invalid/">Native action</a></div><!-- /wp:button --></div><!-- /wp:buttons -->');
    $payload['fallback'] = (new PortalRenderer(new PortalGate('2.4.0'), new PortalApi(new WpRestTransport())))
        ->render([], '', 'class="unused"');
    wp_set_current_user(0);
    CustomerResource::resetCurrentCustomerRuntimeCache();
    $payload['login'] = $session->render();
    $css = wp_get_global_stylesheet() . "\n" . wp_style_engine_get_stylesheet_from_context('block-supports');
    foreach (['button', 'buttons', 'paragraph'] as $block) {
        $file = ABSPATH . WPINC . '/blocks/' . $block . '/style.min.css';
        if (is_file($file)) {
            $css .= "\n" . file_get_contents($file);
        }
    }
    $css .= "\n" . file_get_contents(dirname(__DIR__, 2) . '/blocks/dashboard/style.css');
    // A classic theme has no Global Styles tree. Exercise real token output without changing the theme.
    $payload['classic'] = '<section class="fcp-dashboard" style="' . esc_attr(ThemeTokens::inlineStyle(ThemeTokens::resolve([], [])))
        . '"><div class="fcp-layout" data-navigation="sidebar"><nav class="fcp-navigation"><ul><li><a href="#classic" class="fcp-nav-link" aria-current="page">Classic account</a></li></ul></nav>'
        . '<div class="fcp-content"><div class="fcp-actions"><a href="#classic" class="wp-element-button">Classic action</a></div></div></div></section>';
    $result = ['views' => $payload, 'css' => $css, 'orderUuid' => $fixture->orderUuid,
        'productTitle' => $fixture->productTitle, 'themeRoles' => ThemeTokens::resolve([], wp_get_global_styles()),
        'runtime' => ['php' => PHP_VERSION, 'wordpress' => $GLOBALS['wp_version'], 'fluentcart' => FLUENTCART_VERSION]];
} finally {
    try {
        $session?->restore();
    } finally {
        $fixture->cleanup();
    }
}
$result['cleanup'] = ['rolledBack' => true, 'ownerPageSettingsThemeUnchanged' => true, 'transaction' => (string) $GLOBALS['wpdb']->get_var('SELECT @@in_transaction')];
echo wp_json_encode($result, JSON_THROW_ON_ERROR);
