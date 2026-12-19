<?php

/**
 * Plugin Name: FCHub Fakturownia
 * Plugin URI: https://fchub.co/docs/fchub-fakturownia
 * Description: Fakturownia invoice integration with KSeF 2.0 support for FluentCart
 * Version: 1.1.3
 * Author: Vibe Code
 * Author URI: https://x.com/vcode_sh
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: fchub-fakturownia
 * Requires at least: 7.0
 * Requires PHP: 8.3
 * Tested up to: 7.0
 * Requires Plugins: fluent-cart
 * Update URI: https://fchub.co/fchub-fakturownia
 */

defined('ABSPATH') || exit;

define('FCHUB_FAKTUROWNIA_VERSION', '1.1.3');
define('FCHUB_FAKTUROWNIA_FILE', __FILE__);
define('FCHUB_FAKTUROWNIA_PATH', plugin_dir_path(__FILE__));
define('FCHUB_FAKTUROWNIA_URL', plugin_dir_url(__FILE__));

// Updates come from GitHub releases until this plugin is actually listed on
// WordPress.org. Without it WordPress has no update channel for the plugin at all.
// Guarded because a WordPress.org build deliberately omits the file, and a missing
// updater must mean "no automatic updates", never a fatal on activation.
if (file_exists(__DIR__ . '/lib/GitHubUpdater.php')) {
    require_once __DIR__ . '/lib/GitHubUpdater.php';
    FCHub_GitHub_Updater::register('fchub-fakturownia', plugin_basename(__FILE__), FCHUB_FAKTUROWNIA_VERSION);
}

register_deactivation_hook(__FILE__, function () {
    wp_unschedule_hook('fchub_fakturownia_check_ksef_status');
});

// Autoloader
spl_autoload_register(function ($class) {
    $prefix = 'FChubFakturownia\\';
    $baseDir = FCHUB_FAKTUROWNIA_PATH . 'app/';

    $len = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

    if (file_exists($file)) {
        require_once $file;
    }
});

/**
 * Register the Fakturownia integration with FluentCart.
 * FluentCart registers its integrations on 'init' priority 2,
 * so we use priority 3 to ensure BaseIntegrationManager is available.
 */
add_action('init', function () {
    if (!defined('FLUENTCART_VERSION')) {
        return;
    }

    // Register global settings hooks
    FChubFakturownia\Integration\FakturowniaSettings::register();

    // Register the integration module
    $integration = new FChubFakturownia\Integration\FakturowniaIntegration();
    $integration->register();

    // Register checkout NIP fields
    FChubFakturownia\Checkout\CheckoutFields::register();

    // Register in the "Integration Modules" UI list
    add_filter('fluent_cart/integration/addons', function ($addons) {
        $addons['fakturownia'] = [
            'title'       => __('Fakturownia', 'fchub-fakturownia'),
            'description' => __('Automatically create invoices in Fakturownia with KSeF 2.0 support when orders are paid.', 'fchub-fakturownia'),
            'logo'        => FCHUB_FAKTUROWNIA_URL . 'assets/fchub-fakturownia.svg',
            'enabled'     => FChubFakturownia\Integration\FakturowniaSettings::isConfigured(),
            'config_url'  => admin_url('admin.php?page=fluent-cart#/integrations/fakturownia'),
            'categories'  => ['core'],
        ];
        return $addons;
    });
}, 3);

// Register KSeF status check cron handler
add_action('fchub_fakturownia_check_ksef_status', function ($orderId, $fakturowniaInvoiceId) {
    if (!defined('FLUENTCART_VERSION')) {
        return;
    }

    FChubFakturownia\Handler\InvoiceHandler::pollKsefStatus((int) $orderId, (int) $fakturowniaInvoiceId);
}, 10, 2);

/**
 * PDF proxy endpoint — streams invoice PDF without exposing API token in HTML
 */
add_action('rest_api_init', function () {
    register_rest_route('fchub-fakturownia/v1', '/invoice-pdf/(?P<order_id>\d+)', [
        'methods'             => 'GET',
        'callback'            => function (\WP_REST_Request $request) {
            $orderId = (int) $request->get_param('order_id');
            $order = \FluentCart\App\Models\Order::find($orderId);

            if (!$order) {
                return new \WP_Error('not_found', 'Order not found', ['status' => 404]);
            }

            $invoiceId = $order->getMeta('_fakturownia_invoice_id');
            if (!$invoiceId) {
                return new \WP_Error('no_invoice', 'No invoice for this order', ['status' => 404]);
            }

            $settings = FChubFakturownia\Integration\FakturowniaSettings::getSettings();
            if (empty($settings['domain']) || empty($settings['api_token'])) {
                return new \WP_Error('not_configured', 'Fakturownia not configured', ['status' => 500]);
            }

            $api = new FChubFakturownia\API\FakturowniaAPI($settings['domain'], $settings['api_token']);
            $pdf = $api->downloadInvoicePdf((int) $invoiceId);

            if (isset($pdf['error'])) {
                return new \WP_Error('pdf_error', $pdf['error'], ['status' => 502]);
            }

            $invoiceNumber = $order->getMeta('_fakturownia_invoice_number') ?: 'invoice';
            $filename = sanitize_file_name($invoiceNumber) . '.pdf';

            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            header('Content-Length: ' . strlen($pdf['body']));
            header('Cache-Control: private, max-age=300');

            echo $pdf['body']; // @codingStandardsIgnoreLine
            exit;
        },
        'permission_callback' => function () {
            return current_user_can('manage_options');
        },
    ]);
});

/**
 * Admin notice if FluentCart is not active
 */
add_action('admin_notices', function () {
    if (!defined('FLUENTCART_VERSION')) {
        echo '<div class="notice notice-error"><p>';
        echo esc_html__('FCHub Fakturownia requires FluentCart to be installed and activated.', 'fchub-fakturownia');
        echo '</p></div>';
    }
});

/**
 * Make the Fakturownia integration card clickable on the Integrations page.
 * FluentCart's Vue template doesn't support config_url on addon tiles,
 * so we inject a small script to add click-to-configure behavior.
 */
add_action('admin_enqueue_scripts', function ($hook) {
    if (strpos($hook, 'fluent-cart') === false) {
        return;
    }

    wp_register_script(
        'fchub-fakturownia-admin',
        FCHUB_FAKTUROWNIA_URL . 'assets/admin.js',
        [],
        FCHUB_FAKTUROWNIA_VERSION,
        true
    );
    wp_localize_script('fchub-fakturownia-admin', 'FCHubFakturowniaAdmin', [
        'settingsLabel' => __('Settings', 'fchub-fakturownia'),
    ]);
    wp_enqueue_script('fchub-fakturownia-admin');
});

/**
 * Add Fakturownia info to order admin view
 */
add_action('fluent_cart/after_receipt', function ($data) {
    // Only show Fakturownia details to admins — not on customer-facing receipts
    if (!current_user_can('manage_options')) {
        return;
    }

    // FluentCart passes an array ['order' => $order, 'is_first_time' => bool, ...]
    $order = is_array($data) ? ($data['order'] ?? null) : $data;
    if (!$order || !is_object($order)) {
        return;
    }

    // Batch all _fakturownia_* meta reads in a single query when OrderMeta is available.
    $metaKeys = [
        '_fakturownia_invoice_id',
        '_fakturownia_invoice_number',
        '_fakturownia_invoice_url',
        '_fakturownia_ksef_status',
        '_fakturownia_ksef_id',
        '_fakturownia_ksef_link',
        '_fakturownia_correction_id',
        '_fakturownia_correction_number',
        '_fakturownia_correction_ksef_status',
        '_fakturownia_correction_ksef_id',
    ];
    $metaMap = [];
    if (class_exists('\FluentCart\App\Models\OrderMeta') && !empty($order->id)) {
        $rows = \FluentCart\App\Models\OrderMeta::query()
            ->where('order_id', $order->id)
            ->whereIn('meta_key', $metaKeys)
            ->get();
        foreach ($rows as $row) {
            $metaMap[(string) $row->meta_key] = $row->meta_value;
        }
    } else {
        foreach ($metaKeys as $key) {
            $metaMap[$key] = $order->getMeta($key);
        }
    }

    $invoiceId = $metaMap['_fakturownia_invoice_id'] ?? null;
    if (!$invoiceId) {
        return;
    }

    $invoiceNumber = $metaMap['_fakturownia_invoice_number'] ?? null;
    $invoiceUrl = $metaMap['_fakturownia_invoice_url'] ?? null;
    $ksefStatus = $metaMap['_fakturownia_ksef_status'] ?? null;
    $ksefId = $metaMap['_fakturownia_ksef_id'] ?? null;
    $ksefLink = $metaMap['_fakturownia_ksef_link'] ?? null;
    $correctionId = $metaMap['_fakturownia_correction_id'] ?? null;
    $correctionNumber = $metaMap['_fakturownia_correction_number'] ?? null;

    echo '<div class="fchub-fakturownia-info" style="margin-top: 15px; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">';
    echo '<h4 style="margin-top: 0;">' . esc_html__('Fakturownia Invoice', 'fchub-fakturownia') . '</h4>';

    // Invoice number + link
    if ($invoiceNumber) {
        echo '<p><strong>' . esc_html__('Invoice:', 'fchub-fakturownia') . '</strong> ';
        if ($invoiceUrl) {
            echo '<a href="' . esc_url($invoiceUrl) . '" target="_blank">' . esc_html($invoiceNumber) . '</a>';
        } else {
            echo esc_html($invoiceNumber);
        }

        // PDF link via authenticated REST proxy (API token never exposed in HTML)
        $pdfUrl = add_query_arg(
            '_wpnonce',
            wp_create_nonce('wp_rest'),
            rest_url('fchub-fakturownia/v1/invoice-pdf/' . $order->id)
        );
        echo ' | <a href="' . esc_url($pdfUrl) . '" target="_blank">' . esc_html__('PDF', 'fchub-fakturownia') . '</a>';
        echo '</p>';
    }

    $statusLabels = [
        'ok'             => __('Sent', 'fchub-fakturownia'),
        'processing'     => __('Processing...', 'fchub-fakturownia'),
        'send_error'     => __('Error', 'fchub-fakturownia'),
        'server_error'   => __('Server Error', 'fchub-fakturownia'),
        'not_applicable' => __('N/A', 'fchub-fakturownia'),
        'not_connected'  => __('Not Connected', 'fchub-fakturownia'),
    ];

    $statusColors = [
        'ok'           => '#28a745',
        'processing'   => '#ffc107',
        'send_error'   => '#dc3545',
        'server_error' => '#dc3545',
    ];

    // KSeF status
    if ($ksefStatus) {
        $label = $statusLabels[$ksefStatus] ?? $ksefStatus;
        $color = $statusColors[$ksefStatus] ?? '#6c757d';

        echo '<p><strong>KSeF:</strong> <span style="color: ' . esc_attr($color) . ';">' . esc_html($label) . '</span>';

        if ($ksefId) {
            echo ' - ' . esc_html($ksefId);
        }
        if ($ksefLink) {
            echo ' (<a href="' . esc_url($ksefLink) . '" target="_blank">' . esc_html__('Verify', 'fchub-fakturownia') . '</a>)';
        }
        echo '</p>';
    }

    // Correction invoice
    if ($correctionId) {
        echo '<p><strong>' . esc_html__('Correction:', 'fchub-fakturownia') . '</strong> ';
        echo esc_html($correctionNumber ?: '#' . $correctionId);

        $corrKsefStatus = $metaMap['_fakturownia_correction_ksef_status'] ?? null;
        $corrKsefId = $metaMap['_fakturownia_correction_ksef_id'] ?? null;
        if ($corrKsefStatus) {
            $corrLabel = $statusLabels[$corrKsefStatus] ?? $corrKsefStatus;
            $corrColor = $statusColors[$corrKsefStatus] ?? '#6c757d';
            echo ' <span style="color: ' . esc_attr($corrColor) . ';">(KSeF: ' . esc_html($corrLabel) . ')</span>';
            if ($corrKsefId) {
                echo ' ' . esc_html($corrKsefId);
            }
        }

        echo '</p>';
    }

    echo '</div>';
});
