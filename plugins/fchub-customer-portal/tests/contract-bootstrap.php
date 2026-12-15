<?php

declare(strict_types=1);

// This lane boots the real playground, never the unit-test stubs.
$wpLoad = getenv('FCHUB_CP_WP_LOAD') ?: '/var/www/html/wp-load.php';
if (!is_file($wpLoad)) {
    fwrite(STDERR, "Contract lane needs WordPress at {$wpLoad}. Run it inside the wpcli container.\n");
    exit(1);
}
$_SERVER['HTTP_HOST'] = (string) parse_url((string) (getenv('FCHUB_CANONICAL_URL') ?: 'http://localhost'), PHP_URL_HOST);
$_SERVER['REQUEST_URI'] = '/';
$contractLoader = require dirname(__DIR__) . '/vendor/autoload.php';
// Isolated PHPUnit children must resolve their runner before installed plugins add older vendor loaders.
class_exists(\PHPUnit\Framework\TestCase::class);
require $wpLoad;
$contractLoader->unregister();
$contractLoader->register(true);
if (!defined('FLUENTCART_VERSION')) {
    fwrite(STDERR, "FluentCart is not active in this WordPress.\n");
    exit(1);
}
