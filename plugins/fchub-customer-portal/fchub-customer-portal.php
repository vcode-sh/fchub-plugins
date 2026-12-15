<?php

/**
 * Plugin Name: FCHub - Customer Portal
 * Plugin URI: https://fchub.co
 * Description: A theme-driven, configurable customer dashboard block for FluentCart.
 * Version: 0.1.0
 * Author: Vibe Code
 * Author URI: https://x.com/vcode_sh
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: fchub-customer-portal
 * Domain Path: /languages
 * Requires at least: 7.0
 * Requires PHP: 8.4
 * Requires Plugins: fluent-cart
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

define('FCHUB_CP_VERSION', '0.1.0');
define('FCHUB_CP_FILE', __FILE__);
define('FCHUB_CP_PATH', plugin_dir_path(__FILE__));
define('FCHUB_CP_URL', plugin_dir_url(__FILE__));

// Production ships without Composer, so PSR-4 is resolved here.
spl_autoload_register(static function (string $class): void {
    $prefix = 'FChubCustomerPortal\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = FCHUB_CP_PATH . 'app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

FChubCustomerPortal\Bootstrap\Plugin::boot();
