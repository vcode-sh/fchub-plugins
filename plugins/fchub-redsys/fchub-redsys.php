<?php

/**
 * Plugin Name: FCHub - Redsys
 * Plugin URI: https://fchub.co
 * Description: Redsys payment gateway for FluentCart.
 * Version: 1.0.2
 * Author: Vibe Code
 * Author URI: https://x.com/vcode_sh
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: fchub-redsys
 * Domain Path: /languages
 * Requires at least: 6.7
 * Tested up to:    7.0
 * Requires PHP: 8.3
 * Requires Plugins: fluent-cart
 * Update URI: https://fchub.co/fchub-redsys
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

if (!defined('FCHUB_REDSYS_VERSION')) {
    define('FCHUB_REDSYS_VERSION', '1.0.2');
}

if (!defined('FCHUB_REDSYS_FILE')) {
    define('FCHUB_REDSYS_FILE', __FILE__);
}

if (!defined('FCHUB_REDSYS_PATH')) {
    define('FCHUB_REDSYS_PATH', plugin_dir_path(__FILE__));
}

if (!defined('FCHUB_REDSYS_URL')) {
    define('FCHUB_REDSYS_URL', plugin_dir_url(__FILE__));
}

if (version_compare(PHP_VERSION, '8.3.0', '<')) {
    add_action('admin_notices', static function (): void {
        if (!function_exists('current_user_can') || !current_user_can('activate_plugins')) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html__('FCHub Redsys requires PHP 8.3 or higher.', 'fchub-redsys')
        );
    });

    return;
}

add_action('plugins_loaded', static function (): void {
    $disableUpdater = (defined('FCHUB_REDSYS_DISABLE_UPDATER') && (bool) constant('FCHUB_REDSYS_DISABLE_UPDATER'))
        || (bool) apply_filters('fchub_redsys/disable_github_updater', false);

    if (!$disableUpdater && file_exists(__DIR__ . '/lib/GitHubUpdater.php')) {
        require_once __DIR__ . '/lib/GitHubUpdater.php';
        \FCHub_GitHub_Updater::register('fchub-redsys', plugin_basename(__FILE__), FCHUB_REDSYS_VERSION);
    }
}, 20);

spl_autoload_register(static function (string $class): void {
    $prefix = 'FChubRedsys\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = FCHUB_REDSYS_PATH . 'app/' . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

add_action('init', static function (): void {
    if (function_exists('load_plugin_textdomain')) {
        load_plugin_textdomain('fchub-redsys', false, dirname(plugin_basename(FCHUB_REDSYS_FILE)) . '/languages');
    }

    \FChubRedsys\Bootstrap\Plugin::boot();
}, 3);
