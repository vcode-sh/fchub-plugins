<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$manifestPath = '/portal-harness/manifest.json';
$manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
define('WP_INSTALLING', true);
require '/var/www/html/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
if (!is_blog_installed()) {
    wp_install('Portal acceptance', $manifest['admin']['login'], 'portal-admin@example.invalid', false, '', $manifest['admin']['password']);
}
require_once ABSPATH . 'wp-admin/includes/plugin.php';
foreach (['fluent-cart/fluent-cart.php', 'fchub-customer-portal/fchub-customer-portal.php'] as $plugin) {
    $result = activate_plugin($plugin);
    if (is_wp_error($result)) throw new RuntimeException($result->get_error_message());
}
switch_theme('twentytwentyfive');
update_option('WPLANG', 'en_US');
(new FluentCart\Framework\Http\URL())->sign(site_url('/'), ['fixture' => $manifest['runId']]);
function portal_insert(string $table, array $data): int
{
    global $wpdb;
    if ($wpdb->insert($wpdb->prefix . $table, $data) === false) throw new RuntimeException($table . ': ' . $wpdb->last_error);
    return (int) $wpdb->insert_id;
}
$marker = $manifest['runId'];
$date = '2026-11-01 12:00:00';
foreach (['buyer', 'editor', 'unverified'] as $key) {
    $user = $manifest['users'][$key];
    $id = wp_insert_user(['user_login' => $user['login'], 'user_pass' => $user['password'],
        'user_email' => $user['login'] . '@example.invalid', 'role' => $key === 'editor' ? 'editor' : 'subscriber',
        'first_name' => $key === 'unverified' ? 'Unverified' : 'Portal', 'last_name' => $key === 'editor' ? 'Editor' : 'Buyer']);
    if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
    $manifest['users'][$key]['id'] = $id;
}
$buyer = $manifest['users']['buyer'];
$email = $buyer['login'] . '@example.invalid';
$customer = portal_insert('fct_customers', ['user_id' => $buyer['id'], 'email' => $email,
    'first_name' => 'Portal', 'last_name' => 'Buyer', 'notes' => $marker, 'uuid' => $marker, 'created_at' => $date, 'updated_at' => $date]);
$foreign = portal_insert('fct_customers', ['user_id' => 0, 'email' => $marker . '-foreign@example.invalid',
    'first_name' => 'Foreign', 'last_name' => 'Buyer', 'notes' => $marker, 'uuid' => $marker . '-foreign']);
portal_insert('fct_customers', ['user_id' => $manifest['users']['unverified']['id'],
    'email' => $manifest['users']['unverified']['login'] . '@example.invalid', 'first_name' => 'Unverified',
    'last_name' => 'Buyer', 'notes' => $marker, 'uuid' => $marker . '-unverified']);
update_user_meta($manifest['users']['unverified']['id'], '_fct_email_verification',
    ['email' => $manifest['users']['unverified']['login'] . '@example.invalid', 'verified' => false]);
$product = wp_insert_post(['post_type' => 'fluent-products', 'post_title' => 'Portal Download', 'post_status' => 'publish']);
$variant = portal_insert('fct_product_variations', ['post_id' => $product, 'variation_title' => 'Annual',
    'payment_type' => 'subscription', 'fulfillment_type' => 'digital', 'item_price' => 1200,
    'other_info' => '{"subscription_info":{"billing_interval":"yearly"}}']);
$orderIds = [];
for ($index = 1; $index <= 27; $index++) {
    $orderDate = gmdate('Y-m-d H:i:s', strtotime($date . ' UTC') + $index * 60);
    $orderIds[] = $order = portal_insert('fct_orders', ['customer_id' => $customer, 'uuid' => $marker . '-order-' . $index,
        'invoice_no' => 'PORTAL-' . $index, 'status' => 'completed', 'type' => 'subscription', 'mode' => 'test',
        'payment_method' => 'offline_payment', 'payment_method_title' => 'Offline payment', 'payment_status' => 'paid',
        'currency' => 'USD', 'fulfillment_type' => 'digital', 'subtotal' => 1200, 'total_amount' => 1200,
        'total_paid' => 1200, 'created_at' => $orderDate, 'updated_at' => $orderDate]);
    portal_insert('fct_order_items', ['order_id' => $order, 'post_id' => $product, 'object_id' => $variant,
        'post_title' => 'Portal Download', 'title' => 'Annual', 'quantity' => 1, 'unit_price' => 1200,
        'subtotal' => 1200, 'line_total' => 1200, 'payment_type' => 'subscription', 'fulfillment_type' => 'digital']);
}
$foreignOrder = portal_insert('fct_orders', ['customer_id' => $foreign, 'uuid' => $marker . '-foreign-order',
    'mode' => 'test', 'payment_method' => 'offline_payment', 'currency' => 'USD', 'created_at' => $date, 'updated_at' => $date]);
$subscriptions = [];
foreach (['managed', 'cancel', 'foreign'] as $index => $kind) {
    $subscriptions[$kind] = portal_insert('fct_subscriptions', ['customer_id' => $kind === 'foreign' ? $foreign : $customer,
        'parent_order_id' => $kind === 'foreign' ? $foreignOrder : $orderIds[$index], 'uuid' => $marker . '-' . $kind,
        'product_id' => $product, 'variation_id' => $variant, 'item_name' => ucfirst($kind) . ' Portal Download',
        'currency' => 'USD', 'billing_interval' => 'yearly', 'recurring_amount' => 1200, 'recurring_total' => 1200,
        'bill_count' => 1, 'bill_times' => $kind === 'managed' ? 3 : 0, 'vendor_subscription_id' => '',
        'collection_method' => 'manual', 'status' => 'active', 'current_payment_method' => 'offline_payment',
        'next_billing_date' => '2030-11-01 12:00:00', 'created_at' => $date, 'updated_at' => $date]);
}
$pending = portal_insert('fct_orders', ['parent_id' => $orderIds[1], 'customer_id' => $customer,
    'uuid' => $marker . '-pending', 'type' => 'renewal', 'status' => 'pending', 'payment_status' => 'pending',
    'mode' => 'test', 'currency' => 'USD', 'payment_method' => 'offline_payment', 'total_amount' => 1200, 'created_at' => $date, 'updated_at' => $date]);
$transaction = portal_insert('fct_order_transactions', ['order_id' => $pending, 'subscription_id' => $subscriptions['cancel'],
    'uuid' => $marker . '-pending-transaction', 'status' => 'pending', 'payment_method' => 'offline_payment',
    'payment_mode' => 'test', 'currency' => 'USD', 'total' => 1200, 'created_at' => $date, 'updated_at' => $date]);
$addressIds = [];
foreach (['billing', 'shipping', 'foreign'] as $type) {
    $address = ['type' => $type === 'foreign' ? 'billing' : $type, 'name' => 'Portal Buyer',
        'address_1' => '1 Portal Street', 'address_2' => 'Suite 2', 'city' => 'London', 'state' => 'LND',
        'country' => 'GB', 'postcode' => 'SW1A 1AA'];
    $addressIds[$type] = portal_insert('fct_customer_addresses', $address + ['customer_id' => $type === 'foreign' ? $foreign : $customer,
        'is_primary' => 1, 'label' => ucfirst($type), 'email' => $email, 'phone' => '+442000000000',
        'meta' => '{"company_name":"Portal Ltd","vat_number":"GB123456789"}']);
    if ($type !== 'foreign') portal_insert('fct_order_addresses', $address + ['order_id' => $orderIds[0]]);
}
$upload = wp_upload_dir();
wp_mkdir_p($upload['basedir'] . '/fluent-cart');
file_put_contents($upload['basedir'] . '/fluent-cart/portal.txt', 'Portal acceptance download.');
portal_insert('fct_product_downloads', ['post_id' => $product, 'product_variation_id' => '[]',
    'download_identifier' => $marker, 'title' => 'Portal file', 'file_name' => 'portal.txt',
    'file_path' => 'portal.txt', 'file_size' => '27', 'driver' => 'local']);
$unknown = ['key' => 'future-extension', 'label' => 'Keep me', 'visible' => false, 'extra' => ['enabled' => true, 'nested' => ['preserve']]];
$open = '<!-- wp:fchub-customer-portal/dashboard ' . wp_json_encode(['sections' => [$unknown]]) . ' -->';
$close = '<!-- /wp:fchub-customer-portal/dashboard -->';
$children = '';
foreach (['greeting', 'active-subscriptions', 'recent-orders', 'downloads'] as $widget) {
    $children .= '<!-- wp:fchub-customer-portal/' . $widget . ' /-->';
}
foreach (['page' => $open . $children . $close, 'emptyPage' => $open . $close, 'blankPage' => ''] as $key => $content) {
    $id = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_author' => $manifest['users']['editor']['id'],
        'post_title' => 'Portal ' . $key, 'post_name' => $key === 'page' ? 'account' : strtolower($key), 'post_content' => $content]);
    $manifest[$key] = ['id' => $id, 'path' => '/' . get_post_field('post_name', $id) . '/'];
}
$GLOBALS['wp_rewrite']->set_permalink_structure('/%postname%/');
$settings = new FluentCart\Api\StoreSettings();
$settings->save(['customer_profile_page_id' => $manifest['page']['id'], 'currency' => 'USD', 'store_name' => 'Portal fixture']);
flush_rewrite_rules();
if (trim($settings->get('customer_profile_page_slug'), '/') !== 'account') throw new RuntimeException('Account slug mismatch.');
$manifest['savedUnknownSection'] = $unknown;
$manifest['records'] = ['customerId' => $customer, 'foreignCustomerId' => $foreign, 'orderUuid' => $marker . '-order-1',
    'orderId' => $orderIds[0], 'managedSubscriptionUuid' => $marker . '-managed', 'managedSubscriptionId' => $subscriptions['managed'],
    'cancelSubscriptionUuid' => $marker . '-cancel', 'cancelSubscriptionId' => $subscriptions['cancel'],
    'foreignSubscriptionUuid' => $marker . '-foreign', 'foreignSubscriptionId' => $subscriptions['foreign'],
    'pendingOrderId' => $pending, 'pendingTransactionId' => $transaction, 'foreignAddressId' => $addressIds['foreign'],
    'billingAddressId' => $addressIds['billing'], 'shippingAddressId' => $addressIds['shipping'], 'orderCount' => 28,
    'productTitle' => 'Portal Download', 'downloadTitle' => 'Portal file'];
$manifest['versions']['php'] = PHP_VERSION;
$manifest['versions']['schema'] = get_option('_fluent_cart_db_version');
file_put_contents('/portal-effects/seed.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
chmod('/portal-effects/seed.json', 0600);
echo "Disposable fixture installed.\n";
