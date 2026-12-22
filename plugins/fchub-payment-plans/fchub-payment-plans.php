<?php

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress plugin entry file

/**
 * Plugin Name: FCHub - Payment Plans
 * Plugin URI:  https://fchub.co/fchub-payment-plans
 * Description: Deposit and scheduled balance payment plans for FluentCart.
 * Version:     1.1.1
 * Author:      Vibe Code
 * Author URI:  https://x.com/vcode_sh
 * License:     GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: fchub-payment-plans
 * Domain Path: /languages
 * Requires at least: 6.8
 * Tested up to: 7.0
 * Requires PHP: 8.3
 * Requires Plugins: fluent-cart
 * Update URI:  https://fchub.co/fchub-payment-plans
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

define('FCHUB_PAYMENT_PLANS_VERSION', '1.1.1');
define('FCHUB_PAYMENT_PLANS_FILE', __FILE__);
define('FCHUB_PAYMENT_PLANS_PATH', plugin_dir_path(__FILE__));
define('FCHUB_PAYMENT_PLANS_URL', plugin_dir_url(__FILE__));

if (version_compare(PHP_VERSION, '8.3.0', '<')) {
    add_action('admin_notices', static function (): void {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>';
        echo esc_html__('FCHub - Payment Plans requires PHP 8.3 or newer.', 'fchub-payment-plans');
        echo '</p></div>';
    });

    return;
}

add_action('plugins_loaded', static function (): void {
    $disableUpdater = (defined('FCHUB_PAYMENT_PLANS_DISABLE_UPDATER') && (bool) constant('FCHUB_PAYMENT_PLANS_DISABLE_UPDATER'))
        || (bool) apply_filters('fchub_payment_plans/disable_github_updater', false);

    if (! $disableUpdater && file_exists(__DIR__ . '/lib/GitHubUpdater.php')) {
        require_once __DIR__ . '/lib/GitHubUpdater.php';
        \FCHub_GitHub_Updater::register('fchub-payment-plans', plugin_basename(__FILE__), FCHUB_PAYMENT_PLANS_VERSION);
    }
}, 20);

spl_autoload_register(static function (string $class): void {
    $prefix = 'FChubPaymentPlans\\';
    if (! str_starts_with($class, $prefix)) {
        return;
    }

    $relativeClass = substr($class, strlen($prefix));
    $file = FCHUB_PAYMENT_PLANS_PATH . 'app/' . str_replace('\\', '/', $relativeClass) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, static function (): void {
    \FChubPaymentPlans\Bootstrap\Plugin::activate();
});

add_action('plugins_loaded', static function (): void {
    \FChubPaymentPlans\Bootstrap\Plugin::boot();
});
