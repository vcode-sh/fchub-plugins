<?php

declare(strict_types=1);

require dirname(__DIR__) . '/contract-bootstrap.php';
require dirname(__DIR__) . '/surface/RenderSession.php';
require __DIR__ . '/Markup.php';

use FChubCustomerPortal\Tests\Contract\ContractFixture;
use FChubCustomerPortal\Tests\Contract\MutationGuard;
use FChubCustomerPortal\Tests\Home\Markup;
use FChubCustomerPortal\Tests\Surface\RenderSession;
use FluentCart\Api\Resource\CustomerResource;

$guard = new MutationGuard();
$fixture = null;
$session = null;
try {
    $fixture = new ContractFixture(hostile: true, managedTransaction: true);
    $session = new RenderSession();
    add_filter('pre_option_fluent-cart_enc_key', static fn (): string => base64_encode('0123456789abcdef'));
    wp_set_current_user($fixture->userId);
    CustomerResource::resetCurrentCustomerRuntimeCache();
    $session->route();
    $html = $session->render([], Markup::widgets());
    $css = wp_get_global_stylesheet() . "\n" . wp_style_engine_get_stylesheet_from_context('block-supports');
    foreach (['group', 'columns', 'column', 'paragraph'] as $block) {
        $path = ABSPATH . WPINC . '/blocks/' . $block . '/style.min.css';
        if (is_file($path)) {
            $css .= "\n" . file_get_contents($path);
        }
    }
    $css .= "\n" . file_get_contents(dirname(__DIR__, 2) . '/blocks/dashboard/style.css');
    $result = ['html' => $html, 'css' => $css, 'baseUrl' => $session->baseUrl,
        'orderUuid' => $fixture->orderUuid, 'subscriptionUuid' => $fixture->subscriptionUuid,
        'customerName' => $fixture->customerName, 'productTitle' => $fixture->productTitle,
        'runtime' => ['php' => PHP_VERSION, 'wordpress' => $GLOBALS['wp_version'], 'fluentcart' => FLUENTCART_VERSION]];
} finally {
    try {
        $session?->restore();
    } finally {
        try {
            $fixture?->cleanup();
        } finally {
            $guard->restore();
        }
    }
}
if ($guard->blocked !== []) {
    throw new RuntimeException('Home export attempted a forbidden side effect: ' . implode(', ', $guard->blocked));
}
$result['cleanup'] = ['rolledBack' => true, 'ownerPageSettingsThemeUnchanged' => true,
    'transaction' => (string) $GLOBALS['wpdb']->get_var('SELECT @@in_transaction'),
    'ormTransaction' => (new \FluentCart\App\Models\Customer())->getConnection()->transactionLevel(),
    'blocked' => $guard->blocked];
echo wp_json_encode($result, JSON_THROW_ON_ERROR);
