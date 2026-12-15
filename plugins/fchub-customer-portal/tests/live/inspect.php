<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit(1);
$input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$manifest = json_decode(file_get_contents('/portal-harness/public.json'), true, 512, JSON_THROW_ON_ERROR);
require '/var/www/html/wp-load.php';
global $wpdb;
if ($wpdb->dbname !== $manifest['databaseName'] || $wpdb->prefix !== $manifest['tablePrefix']) throw new RuntimeException('Inspector identity mismatch.');
function portal_effects(): array
{
    global $wpdb;
    $entries = array_map(static fn ($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
        file('/portal-effects/effects.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    $counts = [];
    foreach (['actionscheduler_actions', 'fct_scheduled_actions'] as $table) {
        $name = $wpdb->prefix . $table;
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name)));
        if (!$exists) throw new RuntimeException('Expected scheduler table is absent: ' . $table);
        $counts[$table] = (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . $name . '`');
    }
    return ['setup' => array_values(array_filter($entries, static fn ($e) => $e['phase'] === 'setup')),
        'browser' => array_values(array_filter($entries, static fn ($e) => in_array($e['phase'], ['browser', 'incompatible'], true) && $e['kind'] === 'attempt')),
        'events' => array_values(array_filter($entries, static fn ($e) => $e['kind'] === 'event')),
        'backgroundSuppressions' => array_values(array_filter($entries, static fn ($e) => $e['kind'] === 'background-suppression')),
        'safetyProbes' => array_values(array_filter($entries, static fn ($e) => $e['phase'] === 'safety-probe')),
        'runtimeHooks' => portal_runtime_hooks(),
        'cronCount' => count(_get_cron_array()), 'queueCounts' => $counts];
}
$operation = $input['op'] ?? '';
if ($operation === 'effects') {
    $result = portal_effects();
} elseif ($operation === 'post') {
    $post = get_post((int) ($input['id'] ?? 0));
    if (!$post || $post->post_type !== 'page' || (int) $post->post_author !== $manifest['users']['editor']['id']) {
        throw new RuntimeException('Inspector refuses a non-fixture page.');
    }
    $result = ['id' => $post->ID, 'content' => $post->post_content, 'blocks' => parse_blocks($post->post_content),
        'title' => $post->post_title, 'status' => $post->post_status, 'url' => get_permalink($post)];
} elseif ($operation === 'state') {
    $customerIds = [(int) $manifest['records']['customerId'], (int) $manifest['records']['foreignCustomerId']];
    $ids = implode(',', $customerIds);
    $result = [];
    foreach (['customers' => 'fct_customers', 'addresses' => 'fct_customer_addresses', 'subscriptions' => 'fct_subscriptions',
        'orders' => 'fct_orders'] as $key => $table) {
        $column = $key === 'customers' ? 'id' : 'customer_id';
        $result[$key] = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$table} WHERE {$column} IN ({$ids}) ORDER BY id", ARRAY_A);
    }
    $orderIds = implode(',', array_map(static fn ($order) => (int) $order['id'], $result['orders']));
    foreach (['transactions' => 'fct_order_transactions', 'orderAddresses' => 'fct_order_addresses'] as $key => $table) {
        $result[$key] = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}{$table} WHERE order_id IN ({$orderIds}) ORDER BY id", ARRAY_A);
    }
    $result['activity'] = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}fct_activity ORDER BY id", ARRAY_A);
    $result['customer'] = $result['customers'][0];
    $user = get_userdata($manifest['users']['buyer']['id']);
    $result['user'] = ['ID' => $user->ID, 'user_email' => $user->user_email, 'display_name' => $user->display_name,
        'first_name' => $user->first_name, 'last_name' => $user->last_name];
    $result['editorCustomerCount'] = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}fct_customers WHERE user_id = %d", $manifest['users']['editor']['id']));
    $result['effects'] = portal_effects();
    $result['events'] = $result['effects']['events'];
} else {
    throw new RuntimeException('Unknown read-only inspector operation.');
}
echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
