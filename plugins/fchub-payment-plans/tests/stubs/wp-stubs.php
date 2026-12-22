<?php

declare(strict_types=1);

namespace {
    if (! defined('ABSPATH')) {
        define('ABSPATH', dirname(__DIR__, 2) . '/');
    }

    defined('OBJECT') || define('OBJECT', 'OBJECT');
    defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
    defined('FCHUB_PAYMENT_PLANS_VERSION') || define('FCHUB_PAYMENT_PLANS_VERSION', '1.1.1');
    defined('FCHUB_PAYMENT_PLANS_FILE') || define('FCHUB_PAYMENT_PLANS_FILE', dirname(__DIR__, 2) . '/fchub-payment-plans.php');
    defined('FCHUB_PAYMENT_PLANS_PATH') || define('FCHUB_PAYMENT_PLANS_PATH', dirname(__DIR__, 2) . '/');
    defined('FCHUB_PAYMENT_PLANS_URL') || define('FCHUB_PAYMENT_PLANS_URL', 'https://example.com/wp-content/plugins/fchub-payment-plans/');
    defined('DAY_IN_SECONDS') || define('DAY_IN_SECONDS', 86400);

    if (! class_exists('FCHub_GitHub_Updater')) {
        class FCHub_GitHub_Updater
        {
            public static function register(string $slug, string $pluginFile, string $version): void
            {
                unset($slug, $pluginFile, $version);
            }
        }
    }

    if (! class_exists('WP_Error')) {
        class WP_Error
        {
            public function __construct(
                public string $code = '',
                public string $message = '',
                public mixed $data = null,
            ) {
            }

            public function get_error_code(): string
            {
                return $this->code;
            }

            public function get_error_message(): string
            {
                return $this->message;
            }

            public function get_error_data(): mixed
            {
                return $this->data;
            }
        }
    }

    if (! class_exists('WP_REST_Request')) {
        class WP_REST_Request
        {
            /** @param array<string, mixed> $params */
            /** @var array<string, string> */
            private array $headers;

            /**
             * @param string|array<string, mixed> $method
             * @param string|array<string, mixed> $route
             * @param array<string, mixed> $params
             * @param array<string, string> $headers
             */
            public function __construct(
                private string|array $method = 'GET',
                private string|array $route = '',
                private array $params = [],
                array $headers = [],
            ) {
                if (is_array($method)) {
                    $this->params = $method;
                    $this->method = 'GET';
                    $this->route = '';
                }

                if (is_array($route)) {
                    $this->params = $route;
                    $this->route = '';
                }

                $this->headers = array_change_key_case($headers, CASE_LOWER);
            }

            public function get_param(string $key): mixed
            {
                return $this->params[$key] ?? null;
            }

            /** @return array<string, mixed> */
            public function get_params(): array
            {
                return $this->params;
            }

            /** @return array<string, mixed> */
            public function get_json_params(): array
            {
                return $this->params;
            }

            /** @param array<string, mixed> $params */
            public function set_body_params(array $params): void
            {
                $this->params = array_merge($this->params, $params);
            }

            public function get_method(): string
            {
                return is_string($this->method) ? $this->method : 'GET';
            }

            public function get_route(): string
            {
                return is_string($this->route) ? $this->route : '';
            }

            public function get_header(string $key): string
            {
                return $this->headers[strtolower($key)] ?? '';
            }
        }
    }

    if (! class_exists('WP_REST_Response')) {
        class WP_REST_Response
        {
            /** @param array<string, string> $headers */
            public function __construct(
                public mixed $data = null,
                public int $status = 200,
                public array $headers = [],
            ) {
            }

            public function get_data(): mixed
            {
                return $this->data;
            }

            public function get_status(): int
            {
                return $this->status;
            }
        }
    }

    if (! class_exists('wpdb')) {
        class wpdb
        {
            public string $prefix = 'wp_';
            public string $last_error = '';
            public int $insert_id = 0;

            /** @var list<string> */
            public array $queries = [];

            /** @var list<string> */
            public array $prepared = [];

            /** @var array<string, list<array<string, mixed>>> */
            public array $tables = [];

            public function get_charset_collate(): string
            {
                return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
            }

            public function prepare(string $query, mixed ...$args): string
            {
                $this->prepared[] = $query;
                foreach ($args as $arg) {
                    $replacement = is_numeric($arg) ? (string) $arg : "'" . addslashes((string) $arg) . "'";
                    $query = preg_replace('/%[sd]/', $replacement, $query, 1) ?? $query;
                }

                return $query;
            }

            public function query(string $query): int|false
            {
                $this->queries[] = $query;

                if (preg_match('/^INSERT INTO ([A-Za-z0-9_]+) \((.*?)\) VALUES \((.*?)\)$/s', $query, $matches) === 1) {
                    $table = $matches[1];
                    $columns = array_map(static fn (string $c): string => trim($c, " `"), explode(', ', $matches[2]));
                    $values = fchub_payment_plans_parse_sql_values($matches[3]);
                    $row = [];
                    foreach ($columns as $i => $col) {
                        $row[$col] = $values[$i] ?? null;
                    }
                    ++$this->insert_id;
                    $row['id'] ??= $this->insert_id;
                    $this->tables[$table][] = $row;

                    return 1;
                }

                if (preg_match('/^UPDATE ([A-Za-z0-9_]+) SET (.*?) WHERE (.*)$/s', $query, $matches) === 1) {
                    $table = $matches[1];
                    $updates = fchub_payment_plans_parse_sql_assignments($matches[2]);
                    $where = fchub_payment_plans_parse_sql_where($matches[3]);
                    $affected = 0;
                    foreach ($this->tables[$table] ?? [] as $index => $row) {
                        if (! fchub_payment_plans_row_matches($row, $where)) {
                            continue;
                        }
                        $this->tables[$table][$index] = array_merge($row, $updates);
                        ++$affected;
                    }

                    return $affected;
                }

                return 1;
            }

            /** @param array<string, mixed> $data */
            public function insert(string $table, array $data, ?array $format = null): int|false
            {
                unset($format);

                ++$this->insert_id;
                $data['id'] ??= $this->insert_id;
                $this->tables[$table][] = $data;

                return 1;
            }

            /** @param array<string, mixed> $data @param array<string, mixed> $where */
            public function update(string $table, array $data, array $where, ?array $format = null, ?array $whereFormat = null): int|false
            {
                unset($format, $whereFormat);

                $affected = 0;
                foreach ($this->tables[$table] ?? [] as $index => $row) {
                    if (! fchub_payment_plans_row_matches($row, $where)) {
                        continue;
                    }

                    $this->tables[$table][$index] = array_merge($row, $data);
                    ++$affected;
                }

                return $affected;
            }

            /** @param array<string, mixed> $where */
            public function delete(string $table, array $where, ?array $whereFormat = null): int|false
            {
                unset($whereFormat);

                $before = count($this->tables[$table] ?? []);
                $this->tables[$table] = array_values(array_filter(
                    $this->tables[$table] ?? [],
                    static fn (array $row): bool => ! fchub_payment_plans_row_matches($row, $where),
                ));

                return $before - count($this->tables[$table]);
            }

            /**
             * @return array<string, mixed>|object|null
             */
            public function get_row(string $query, string $output = OBJECT): array|object|null
            {
                $rows = $this->get_results($query, $output);

                return $rows[0] ?? null;
            }

            public function get_var(string $query): string|int|float|null
            {
                $this->queries[] = $query;
                if (str_contains($query, 'COUNT(*)')) {
                    return 0;
                }

                $table = fchub_payment_plans_extract_table_from_query($query);
                $rows = $table !== '' ? ($this->tables[$table] ?? []) : [];
                $rows = fchub_payment_plans_filter_rows_from_query($rows, $query);

                if ($rows === []) {
                    return null;
                }

                if (preg_match('/SELECT\s+`?([a-zA-Z0-9_]+)`?/i', $query, $matches) === 1) {
                    $col = $matches[1];
                    $val = $rows[0][$col] ?? null;

                    return is_string($val) || is_int($val) || is_float($val) ? $val : null;
                }

                return null;
            }

            /** @return list<array<string, mixed>|object> */
            public function get_results(string $query, string $output = OBJECT): array
            {
                $this->queries[] = $query;
                $table = fchub_payment_plans_extract_table_from_query($query);
                $rows = $table !== '' ? ($this->tables[$table] ?? []) : [];
                $rows = fchub_payment_plans_filter_rows_from_query($rows, $query);

                if ($output === ARRAY_A) {
                    return $rows;
                }

                return array_map(static fn (array $row): object => (object) $row, $rows);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    function fchub_payment_plans_row_matches(array $row, array $where): bool
    {
        foreach ($where as $key => $value) {
            if ((string) ($row[$key] ?? '') !== (string) $value) {
                return false;
            }
        }

        return true;
    }

    function fchub_payment_plans_extract_table_from_query(string $query): string
    {
        if (preg_match('/FROM\s+`?([a-zA-Z0-9_]+)`?/i', $query, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    function fchub_payment_plans_filter_rows_from_query(array $rows, string $query): array
    {
        $filters = [
            'id' => '/\bid\s*=\s*([0-9]+)/i',
            'uuid' => "/\buuid\s*=\s*'([^']*)'/i",
            'deposit_order_id' => '/\bdeposit_order_id\s*=\s*([0-9]+)/i',
            'schedule_id' => '/\bschedule_id\s*=\s*([0-9]+)/i',
            'user_id' => '/\buser_id\s*=\s*([0-9]+)/i',
            'object_id' => '/\bobject_id\s*=\s*([0-9]+)/i',
            'meta_key' => "/\bmeta_key\s*=\s*'([^']*)'/i",
            'object_type' => "/\bobject_type\s*=\s*'([^']*)'/i",
        ];

        foreach ($filters as $column => $pattern) {
            if (preg_match($pattern, $query, $matches) !== 1) {
                continue;
            }

            $expected = (string) $matches[1];
            $rows = array_values(array_filter(
                $rows,
                static fn (array $row): bool => (string) ($row[$column] ?? '') === $expected,
            ));
        }

        return $rows;
    }

    /**
     * @return list<string|int|null>
     */
    function fchub_payment_plans_parse_sql_values(string $raw): array
    {
        $values = [];
        $len = strlen($raw);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && ($raw[$i] === ' ' || $raw[$i] === ',')) {
                ++$i;
            }
            if ($i >= $len) {
                break;
            }
            if ($raw[$i] === "'") {
                ++$i;
                $buf = '';
                while ($i < $len) {
                    if ($raw[$i] === '\\' && $i + 1 < $len) {
                        $buf .= $raw[$i + 1];
                        $i += 2;
                        continue;
                    }
                    if ($raw[$i] === "'") {
                        ++$i;
                        break;
                    }
                    $buf .= $raw[$i];
                    ++$i;
                }
                $values[] = $buf;
            } else {
                $start = $i;
                while ($i < $len && $raw[$i] !== ',') {
                    ++$i;
                }
                $token = trim(substr($raw, $start, $i - $start));
                if (strtoupper($token) === 'NULL') {
                    $values[] = null;
                } elseif (is_numeric($token)) {
                    $values[] = (int) $token;
                } else {
                    $values[] = $token;
                }
            }
        }

        return $values;
    }

    /**
     * @return array<string, string|int|null>
     */
    function fchub_payment_plans_parse_sql_assignments(string $raw): array
    {
        $result = [];
        if (preg_match_all("/`?([A-Za-z0-9_]+)`?\s*=\s*(NULL|'((?:\\\\.|[^'\\\\])*)'|-?\d+)/i", $raw, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $col = $match[1];
                $valToken = $match[2];
                if (strtoupper($valToken) === 'NULL') {
                    $result[$col] = null;
                } elseif (str_starts_with($valToken, "'")) {
                    $result[$col] = stripslashes($match[3]);
                } else {
                    $result[$col] = (int) $valToken;
                }
            }
        }

        return $result;
    }

    /**
     * @return array<string, string|int|null>
     */
    function fchub_payment_plans_parse_sql_where(string $raw): array
    {
        return fchub_payment_plans_parse_sql_assignments($raw);
    }

    function fchub_payment_plans_reset_test_environment(): void
    {
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['_fchub_payment_plans_test_actions'] = [];
        $GLOBALS['_fchub_payment_plans_test_filters'] = [];
        $GLOBALS['_fchub_payment_plans_test_options'] = [];
        $GLOBALS['fchub_payment_plans_test_options'] = [];
        $GLOBALS['_fchub_payment_plans_test_transients'] = [];
        $GLOBALS['_fchub_payment_plans_test_routes'] = [];
        $GLOBALS['_fchub_payment_plans_test_menu_pages'] = [];
        $GLOBALS['_fchub_payment_plans_test_scheduled_actions'] = [];
        $GLOBALS['_fchub_payment_plans_test_did_actions'] = [];
        $GLOBALS['_fchub_payment_plans_test_dbdelta'] = [];
        $GLOBALS['_fchub_payment_plans_test_scripts'] = [];
        $GLOBALS['_fchub_payment_plans_test_styles'] = [];
        $GLOBALS['_fchub_payment_plans_test_registered_scripts'] = [];
        $GLOBALS['_fchub_payment_plans_test_registered_styles'] = [];
        $GLOBALS['_fchub_payment_plans_test_inline_scripts'] = [];
        $GLOBALS['_fchub_payment_plans_test_script_translations'] = [];
        $GLOBALS['_fchub_payment_plans_test_textdomains'] = [];
        $GLOBALS['_fchub_payment_plans_test_primed_posts'] = [];
        $GLOBALS['_fchub_payment_plans_test_next_action_id'] = 0;
        $GLOBALS['_fchub_payment_plans_test_current_user_can'] = true;
        $GLOBALS['_fchub_payment_plans_test_post_statuses'] = [];
        $GLOBALS['_fchub_payment_plans_test_users'] = [];
        $GLOBALS['_fchub_payment_plans_test_mail'] = [];
        $GLOBALS['_fchub_payment_plans_test_locale'] = 'en_US';
        if (class_exists('\\FluentCart\\App\\Modules\\PaymentMethods\\Core\\GatewayManager')) {
            \FluentCart\App\Modules\PaymentMethods\Core\GatewayManager::$gateways = [];
        }
        if (class_exists('\\FluentCart\\Api\\FluentCartGeneralApi')) {
            \FluentCart\Api\FluentCartGeneralApi::reset();
        }
        if (class_exists('\\FluentCart\\Api\\Resource\\CustomerResource')) {
            \FluentCart\Api\Resource\CustomerResource::reset();
        }
        if (class_exists('\\FluentCart\\App\\Models\\Product')) {
            \FluentCart\App\Models\Product::reset();
        }
        if (class_exists('\\FluentCart\\App\\Models\\Order')) {
            \FluentCart\App\Models\Order::reset();
        }
        if (class_exists('\\FluentCart\\App\\Models\\OrderItem')) {
            \FluentCart\App\Models\OrderItem::reset();
        }
        if (class_exists('\\FluentCart\\App\\Models\\Customer')) {
            \FluentCart\App\Models\Customer::reset();
        }
        if (class_exists('\\FluentCart\\App\\Models\\Subscription')) {
            \FluentCart\App\Models\Subscription::reset();
        }
        if (class_exists('\\FluentCart\\App\\Helpers\\CartHelper')) {
            \FluentCart\App\Helpers\CartHelper::$cart = null;
        }
        $_GET = [];
        $_POST = [];
        $_REQUEST = [];
        $_SERVER = [];
    }

    if (! isset($GLOBALS['wpdb']) || ! $GLOBALS['wpdb'] instanceof wpdb) {
        fchub_payment_plans_reset_test_environment();
    }

    if (! function_exists('__')) {
        function __(string $text, string $domain = 'default'): string
        {
            unset($domain);

            return $text;
        }
    }

    if (! function_exists('esc_html__')) {
        function esc_html__(string $text, string $domain = 'default'): string
        {
            return esc_html(__($text, $domain));
        }
    }

    if (! function_exists('esc_html_e')) {
        function esc_html_e(string $text, string $domain = 'default'): void
        {
            echo esc_html__($text, $domain);
        }
    }

    if (! function_exists('esc_html')) {
        function esc_html(string $text): string
        {
            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }

    if (! function_exists('esc_attr')) {
        function esc_attr(string $text): string
        {
            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }

    if (! function_exists('esc_url')) {
        function esc_url(string $url): string
        {
            return esc_attr($url);
        }
    }

    if (! function_exists('wp_kses')) {
        /**
         * @param array<string, mixed> $allowedHtml
         */
        function wp_kses(string $content, array $allowedHtml): string
        {
            unset($allowedHtml);

            return $content;
        }
    }

    if (! function_exists('sanitize_text_field')) {
        function sanitize_text_field(string $text): string
        {
            return trim(strip_tags($text));
        }
    }

    if (! function_exists('sanitize_textarea_field')) {
        function sanitize_textarea_field(string $text): string
        {
            return trim(strip_tags($text));
        }
    }

    if (! function_exists('sanitize_key')) {
        function sanitize_key(string $key): string
        {
            return preg_replace('/[^a-z0-9_\\-]/', '', strtolower($key)) ?? '';
        }
    }

    if (! function_exists('sanitize_url')) {
        function sanitize_url(string $url): string
        {
            return trim($url);
        }
    }

    if (! function_exists('wp_unslash')) {
        function wp_unslash(mixed $value): mixed
        {
            return is_string($value) ? stripslashes($value) : $value;
        }
    }

    if (! function_exists('wp_json_encode')) {
        function wp_json_encode(mixed $value, int $flags = 0): string|false
        {
            return json_encode($value, $flags);
        }
    }

    if (! function_exists('wp_timezone')) {
        function wp_timezone(): DateTimeZone
        {
            return new DateTimeZone('Europe/Warsaw');
        }
    }

    if (! function_exists('wp_timezone_string')) {
        function wp_timezone_string(): string
        {
            return wp_timezone()->getName();
        }
    }

    if (! function_exists('current_time')) {
        function current_time(string $type = 'mysql', bool $gmt = false): string|int
        {
            $timezone = $gmt ? new DateTimeZone('UTC') : wp_timezone();
            $now = new DateTimeImmutable('2026-04-24 12:00:00', $timezone);

            return match ($type) {
                'timestamp' => $now->getTimestamp(),
                default => $now->format('Y-m-d H:i:s'),
            };
        }
    }

    if (! function_exists('determine_locale')) {
        function determine_locale(): string
        {
            return (string) ($GLOBALS['_fchub_payment_plans_test_locale'] ?? 'en_US');
        }
    }

    if (! function_exists('get_locale')) {
        function get_locale(): string
        {
            return determine_locale();
        }
    }

    if (! function_exists('is_wp_error')) {
        function is_wp_error(mixed $thing): bool
        {
            return $thing instanceof WP_Error;
        }
    }

    if (! function_exists('get_option')) {
        function get_option(string $option, mixed $default = false): mixed
        {
            return $GLOBALS['_fchub_payment_plans_test_options'][$option]
                ?? $GLOBALS['fchub_payment_plans_test_options'][$option]
                ?? $default;
        }
    }

    if (! function_exists('update_option')) {
        function update_option(string $option, mixed $value, bool|string|null $autoload = null): bool
        {
            $GLOBALS['_fchub_payment_plans_test_options'][$option] = $value;
            $GLOBALS['fchub_payment_plans_test_options'][$option] = $value;
            $GLOBALS['_fchub_payment_plans_test_option_autoload'][$option] = $autoload;

            return true;
        }
    }

    if (! function_exists('delete_option')) {
        function delete_option(string $option): bool
        {
            unset($GLOBALS['_fchub_payment_plans_test_options'][$option]);

            return true;
        }
    }

    if (! function_exists('get_transient')) {
        function get_transient(string $transient): mixed
        {
            if (! array_key_exists($transient, $GLOBALS['_fchub_payment_plans_test_transients'] ?? [])) {
                return false;
            }

            return $GLOBALS['_fchub_payment_plans_test_transients'][$transient];
        }
    }

    if (! function_exists('set_transient')) {
        function set_transient(string $transient, mixed $value, int $expiration = 0): bool
        {
            $GLOBALS['_fchub_payment_plans_test_transients'][$transient] = $value;
            $GLOBALS['_fchub_payment_plans_test_transient_ttls'][$transient] = $expiration;

            return true;
        }
    }

    if (! function_exists('delete_transient')) {
        function delete_transient(string $transient): bool
        {
            unset($GLOBALS['_fchub_payment_plans_test_transients'][$transient]);
            unset($GLOBALS['_fchub_payment_plans_test_transient_ttls'][$transient]);

            return true;
        }
    }

    if (! function_exists('_prime_post_caches')) {
        /**
         * @param list<int> $ids
         */
        function _prime_post_caches(array $ids, bool $updateTermCache = true, bool $updateMetaCache = true): void
        {
            unset($updateTermCache, $updateMetaCache);
            $GLOBALS['_fchub_payment_plans_test_primed_posts'][] = $ids;
        }
    }

    if (! function_exists('add_action')) {
        function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            $GLOBALS['_fchub_payment_plans_test_actions'][$hook][] = compact('callback', 'priority', 'acceptedArgs');
        }
    }

    if (! function_exists('add_filter')) {
        function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            $GLOBALS['_fchub_payment_plans_test_filters'][$hook][] = compact('callback', 'priority', 'acceptedArgs');
        }
    }

    if (! function_exists('apply_filters')) {
        function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
        {
            $callbacks = $GLOBALS['_fchub_payment_plans_test_filters'][$hook] ?? [];
            usort($callbacks, static fn (array $left, array $right): int => ($left['priority'] ?? 10) <=> ($right['priority'] ?? 10));

            foreach ($callbacks as $callback) {
                $acceptedArgs = (int) ($callback['acceptedArgs'] ?? 1);
                $value = $callback['callback'](...array_slice(array_merge([$value], $args), 0, $acceptedArgs));
            }

            return $value;
        }
    }

    if (! function_exists('do_action')) {
        function do_action(string $hook, mixed ...$args): void
        {
            $callbacks = $GLOBALS['_fchub_payment_plans_test_actions'][$hook] ?? [];
            usort($callbacks, static fn (array $left, array $right): int => ($left['priority'] ?? 10) <=> ($right['priority'] ?? 10));

            foreach ($callbacks as $callback) {
                $acceptedArgs = (int) ($callback['acceptedArgs'] ?? 1);
                $callback['callback'](...array_slice($args, 0, $acceptedArgs));
            }
        }
    }

    if (! function_exists('did_action')) {
        function did_action(string $hook): int
        {
            return (int) ($GLOBALS['_fchub_payment_plans_test_did_actions'][$hook] ?? 0);
        }
    }

    if (! function_exists('current_user_can')) {
        function current_user_can(string $capability, mixed ...$args): bool
        {
            unset($capability, $args);

            return (bool) (
                $GLOBALS['_fchub_payment_plans_test_current_user_can']
                ?? $GLOBALS['_fchub_pp_can_manage']
                ?? true
            );
        }
    }

    if (! function_exists('get_post_status')) {
        function get_post_status(int $post = 0): string|false
        {
            $statuses = $GLOBALS['_fchub_payment_plans_test_post_statuses'] ?? [];
            if (is_array($statuses) && array_key_exists($post, $statuses)) {
                $status = $statuses[$post];

                return is_string($status) ? $status : false;
            }

            return 'publish';
        }
    }

    if (! function_exists('is_user_logged_in')) {
        function is_user_logged_in(): bool
        {
            return true;
        }
    }

    if (! function_exists('is_email')) {
        function is_email(string $email): string|false
        {
            return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : false;
        }
    }

    if (! function_exists('get_userdata')) {
        function get_userdata(int $userId): object|false
        {
            $users = $GLOBALS['_fchub_payment_plans_test_users'] ?? [];

            return is_array($users) && isset($users[$userId]) ? (object) $users[$userId] : false;
        }
    }

    if (! function_exists('wp_mail')) {
        /** @param string|list<string> $to */
        function wp_mail(string|array $to, string $subject, string $message): bool
        {
            $GLOBALS['_fchub_payment_plans_test_mail'][] = compact('to', 'subject', 'message');

            return true;
        }
    }

    if (! function_exists('is_admin')) {
        function is_admin(): bool
        {
            return (bool) ($GLOBALS['_fchub_payment_plans_test_is_admin'] ?? true);
        }
    }

    if (! function_exists('wp_doing_ajax')) {
        function wp_doing_ajax(): bool
        {
            return (bool) ($GLOBALS['_fchub_payment_plans_test_doing_ajax'] ?? false);
        }
    }

    if (! function_exists('admin_url')) {
        function admin_url(string $path = ''): string
        {
            return 'https://example.com/wp-admin/' . ltrim($path, '/');
        }
    }

    if (! function_exists('home_url')) {
        function home_url(string $path = ''): string
        {
            return 'https://example.com' . ($path === '' ? '' : '/' . ltrim($path, '/'));
        }
    }

    if (! function_exists('add_query_arg')) {
        /** @param array<string, mixed> $args */
        function add_query_arg(array $args, string $url): string
        {
            return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($args);
        }
    }

    if (! function_exists('get_current_user_id')) {
        function get_current_user_id(): int
        {
            return (int) ($GLOBALS['_fchub_payment_plans_test_current_user_id'] ?? 0);
        }
    }

    if (! function_exists('rest_url')) {
        function rest_url(string $path = ''): string
        {
            return 'https://example.com/wp-json/' . ltrim($path, '/');
        }
    }

    if (! function_exists('wp_create_nonce')) {
        function wp_create_nonce(string $action): string
        {
            return 'nonce-' . $action;
        }
    }

    if (! function_exists('wp_verify_nonce')) {
        function wp_verify_nonce(string $nonce, string $action): int|false
        {
            return $nonce === 'nonce-' . $action ? 1 : false;
        }
    }

    if (! function_exists('check_admin_referer')) {
        function check_admin_referer(string $action, string $queryArg = '_wpnonce'): int|false
        {
            $nonce = isset($_REQUEST[$queryArg]) ? (string) $_REQUEST[$queryArg] : '';

            return wp_verify_nonce($nonce, $action);
        }
    }

    if (! function_exists('wp_nonce_field')) {
        function wp_nonce_field(string $action, string $name = '_wpnonce', bool $referer = true, bool $display = true): string
        {
            unset($referer);
            $field = '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr(wp_create_nonce($action)) . '">';
            if ($display) {
                echo $field;
            }

            return $field;
        }
    }

    if (! function_exists('checked')) {
        function checked(mixed $checked, mixed $current = true, bool $display = true): string
        {
            $result = $checked == $current ? 'checked="checked"' : '';

            if ($display) {
                echo $result;
            }

            return $result;
        }
    }

    if (! function_exists('add_menu_page')) {
        function add_menu_page(
            string $pageTitle,
            string $menuTitle,
            string $capability,
            string $menuSlug,
            ?callable $callback = null,
            string $iconUrl = '',
            int|float|null $position = null,
        ): string {
            $GLOBALS['_fchub_payment_plans_test_menu_pages'][$menuSlug] = compact(
                'pageTitle',
                'menuTitle',
                'capability',
                'callback',
                'iconUrl',
                'position',
            );

            return 'toplevel_page_' . $menuSlug;
        }
    }

    if (! function_exists('register_rest_route')) {
        /** @param array<int|string, mixed> $args */
        function register_rest_route(string $namespace, string $route, array $args, bool $override = false): bool
        {
            unset($override);
            $GLOBALS['_fchub_payment_plans_test_routes'][$namespace . $route] = $args;
            $GLOBALS['_fchub_pp_rest_routes'][$namespace . $route] = $args;

            return true;
        }
    }

    if (! function_exists('rest_ensure_response')) {
        function rest_ensure_response(mixed $response): WP_REST_Response
        {
            return $response instanceof WP_REST_Response ? $response : new WP_REST_Response($response);
        }
    }

    if (! function_exists('plugin_dir_path')) {
        function plugin_dir_path(string $file): string
        {
            return dirname($file) . '/';
        }
    }

    if (! function_exists('plugin_dir_url')) {
        function plugin_dir_url(string $file): string
        {
            return 'https://example.com/wp-content/plugins/' . basename(dirname($file)) . '/';
        }
    }

    if (! function_exists('plugin_basename')) {
        function plugin_basename(string $file): string
        {
            return basename(dirname($file)) . '/' . basename($file);
        }
    }

    if (! function_exists('register_activation_hook')) {
        function register_activation_hook(string $file, callable $callback): void
        {
            $GLOBALS['_fchub_payment_plans_test_activation_hook'] = [$file, $callback];
        }
    }

    if (! function_exists('absint')) {
        function absint(mixed $value): int
        {
            return abs((int) $value);
        }
    }

    if (! function_exists('wp_die')) {
        /**
         * @param array<string, mixed>|string $args
         */
        function wp_die(string $message, string $title = '', array|string $args = []): never
        {
            unset($title, $args);
            throw new \RuntimeException($message);
        }
    }

    if (! function_exists('wp_generate_uuid4')) {
        function wp_generate_uuid4(): string
        {
            return '00000000-0000-4000-8000-000000000000';
        }
    }

    if (! function_exists('wp_register_script')) {
        /**
         * @param list<string> $deps
         * @param array<string, mixed>|bool $args
         */
        function wp_register_script(
            string $handle,
            string|false $src = '',
            array $deps = [],
            string|bool|null $ver = false,
            array|bool $args = false,
        ): bool {
            $GLOBALS['_fchub_payment_plans_test_registered_scripts'][$handle] = compact('src', 'deps', 'ver', 'args');

            return true;
        }
    }

    if (! function_exists('wp_register_style')) {
        /**
         * @param list<string> $deps
         */
        function wp_register_style(
            string $handle,
            string|false $src = '',
            array $deps = [],
            string|bool|null $ver = false,
            string $media = 'all',
        ): bool {
            $GLOBALS['_fchub_payment_plans_test_registered_styles'][$handle] = compact('src', 'deps', 'ver', 'media');

            return true;
        }
    }

    if (! function_exists('wp_enqueue_script')) {
        /**
         * @param list<string> $deps
         * @param array<string, mixed>|bool $args
         */
        function wp_enqueue_script(
            string $handle,
            string $src = '',
            array $deps = [],
            string|bool|null $ver = false,
            array|bool $args = false,
        ): void {
            if ($src !== '') {
                $GLOBALS['_fchub_payment_plans_test_registered_scripts'][$handle] = compact('src', 'deps', 'ver', 'args');
            }
            $GLOBALS['_fchub_payment_plans_test_scripts'][$handle] = compact('src', 'deps', 'ver', 'args');
        }
    }

    if (! function_exists('wp_enqueue_style')) {
        /**
         * @param list<string> $deps
         */
        function wp_enqueue_style(
            string $handle,
            string $src = '',
            array $deps = [],
            string|bool|null $ver = false,
            string $media = 'all',
        ): void {
            if ($src !== '') {
                $GLOBALS['_fchub_payment_plans_test_registered_styles'][$handle] = compact('src', 'deps', 'ver', 'media');
            }
            $GLOBALS['_fchub_payment_plans_test_styles'][$handle] = compact('src', 'deps', 'ver', 'media');
        }
    }

    if (! function_exists('wp_script_is')) {
        function wp_script_is(string $handle, string $status = 'enqueued'): bool
        {
            if ($status === 'registered') {
                return isset($GLOBALS['_fchub_payment_plans_test_registered_scripts'][$handle]);
            }

            return isset($GLOBALS['_fchub_payment_plans_test_scripts'][$handle]);
        }
    }

    if (! function_exists('wp_style_is')) {
        function wp_style_is(string $handle, string $status = 'enqueued'): bool
        {
            if ($status === 'registered') {
                return isset($GLOBALS['_fchub_payment_plans_test_registered_styles'][$handle]);
            }

            return isset($GLOBALS['_fchub_payment_plans_test_styles'][$handle]);
        }
    }

    if (! function_exists('wp_add_inline_script')) {
        function wp_add_inline_script(string $handle, string $data, string $position = 'after'): bool
        {
            if (! isset($GLOBALS['_fchub_payment_plans_test_registered_scripts'][$handle])) {
                return false;
            }

            $GLOBALS['_fchub_payment_plans_test_inline_scripts'][$handle][] = compact('data', 'position');

            return true;
        }
    }

    if (! function_exists('wp_set_script_translations')) {
        function wp_set_script_translations(string $handle, string $domain = 'default', string $path = ''): bool
        {
            $GLOBALS['_fchub_payment_plans_test_script_translations'][$handle] = compact('domain', 'path');

            return true;
        }
    }

    if (! function_exists('as_schedule_single_action')) {
        /**
         * @param array<string, mixed> $args
         */
        function as_schedule_single_action(
            int $timestamp,
            string $hook,
            array $args = [],
            string $group = '',
            bool $unique = false,
            int $priority = 10,
        ): int {
            // Like ActionScheduler_DBStore: "unique" means one open action per hook and group, whatever the arguments.
            if ($unique && as_has_scheduled_action($hook, null, $group)) {
                return 0;
            }

            $id = (int) (($GLOBALS['_fchub_payment_plans_test_next_action_id'] ?? 0) + 1);
            $GLOBALS['_fchub_payment_plans_test_next_action_id'] = $id;
            $GLOBALS['_fchub_payment_plans_test_scheduled_actions'][$id] = [
                'id' => $id,
                'timestamp' => $timestamp,
                'hook' => $hook,
                'args' => $args,
                'group' => $group,
                'priority' => $priority,
                'status' => 'pending',
            ];

            return $id;
        }
    }

    if (! function_exists('as_enqueue_async_action')) {
        /**
         * @param array<string, mixed> $args
         */
        function as_enqueue_async_action(string $hook, array $args = [], string $group = '', bool $unique = false, int $priority = 10): int
        {
            return as_schedule_single_action(current_time('timestamp', true), $hook, $args, $group, $unique, $priority);
        }
    }

    if (! function_exists('as_has_scheduled_action')) {
        /**
         * @param array<string, mixed>|null $args
         */
        function as_has_scheduled_action(string $hook, ?array $args = null, string $group = ''): bool
        {
            foreach ($GLOBALS['_fchub_payment_plans_test_scheduled_actions'] ?? [] as $action) {
                if (($action['hook'] ?? '') !== $hook || ($action['group'] ?? '') !== $group) {
                    continue;
                }

                if ($args !== null && ($action['args'] ?? []) !== $args) {
                    continue;
                }

                return true;
            }

            return false;
        }
    }

    if (! function_exists('as_next_scheduled_action')) {
        /**
         * @param array<string, mixed>|null $args
         */
        function as_next_scheduled_action(string $hook, ?array $args = null, string $group = ''): int|false
        {
            $next = false;
            foreach ($GLOBALS['_fchub_payment_plans_test_scheduled_actions'] ?? [] as $action) {
                if (($action['hook'] ?? '') !== $hook || ($action['group'] ?? '') !== $group) {
                    continue;
                }

                if ($args !== null && ($action['args'] ?? []) !== $args) {
                    continue;
                }

                $timestamp = (int) $action['timestamp'];
                $next = $next === false ? $timestamp : min($next, $timestamp);
            }

            return $next;
        }
    }

    if (! function_exists('as_unschedule_action')) {
        /**
         * @param array<string, mixed>|null $args
         */
        function as_unschedule_action(string $hook, ?array $args = null, string $group = ''): ?int
        {
            foreach ($GLOBALS['_fchub_payment_plans_test_scheduled_actions'] ?? [] as $id => $action) {
                if (($action['hook'] ?? '') !== $hook || ($action['group'] ?? '') !== $group) {
                    continue;
                }

                if ($args !== null && ($action['args'] ?? []) !== $args) {
                    continue;
                }

                unset($GLOBALS['_fchub_payment_plans_test_scheduled_actions'][$id]);

                return (int) $id;
            }

            return null;
        }
    }

    if (! function_exists('load_plugin_textdomain')) {
        function load_plugin_textdomain(string $domain, bool $deprecated = false, string $path = ''): bool
        {
            $GLOBALS['_fchub_payment_plans_test_textdomains'][] = compact('domain', 'deprecated', 'path');

            return true;
        }
    }

    if (! function_exists('dbDelta')) {
        /** @return list<string> */
        function dbDelta(string $sql): array
        {
            $GLOBALS['_fchub_payment_plans_test_dbdelta'][] = $sql;
            $GLOBALS['fchub_payment_plans_test_delta_sql'][] = $sql;

            return [$sql];
        }
    }
}

namespace FluentCart\Api {
    final class FluentCartGeneralApi
    {
        /** @var array<string, array<string, mixed>> */
        public static array $customerDashboardEndpoints = [];

        private static ?self $instance = null;

        public static function reset(): void
        {
            self::$customerDashboardEndpoints = [];
            self::$instance = null;
        }

        public static function getInstance(): self
        {
            self::$instance ??= new self();

            return self::$instance;
        }

        /**
         * @param array<string, mixed> $args
         */
        public function addCustomerDashboardEndpoint(string $slug, array $args = []): void
        {
            self::$customerDashboardEndpoints[$slug] = $args;
        }
    }
}

namespace FluentCart\Api\Resource {
    final class CustomerResource
    {
        public static ?object $currentCustomer = null;

        public static function reset(): void
        {
            self::$currentCustomer = null;
        }

        public static function getCurrentCustomer(bool $createIfNotExists = false): ?object
        {
            unset($createIfNotExists);

            if (self::$currentCustomer !== null) {
                return self::$currentCustomer;
            }

            $userId = \get_current_user_id();
            foreach (\FluentCart\App\Models\Customer::$records as $customer) {
                if ($customer->user_id === $userId) {
                    return $customer;
                }
            }

            return null;
        }
    }
}

namespace FluentCart\App\Models {
    final class Product
    {
        /** @var array<int, self> */
        public static array $records = [];

        /** @var array<int, array<string, mixed>> */
        public static array $meta = [];

        public int $ID;

        public function __construct(int|array $id)
        {
            $this->ID = is_array($id) ? (int) ($id['ID'] ?? 0) : $id;
        }

        public static function reset(): void
        {
            self::$records = [];
            self::$meta = [];
        }

        public static function seed(int $id): self
        {
            $product = new self($id);
            self::$records[$id] = $product;

            return $product;
        }

        public static function query(): object
        {
            return new class {
                public function find(int $id): ?Product
                {
                    return Product::$records[$id] ?? null;
                }
            };
        }

        public function getProductMeta(string $metaKey, ?string $objectType = null, mixed $default = null): mixed
        {
            unset($objectType);

            return self::$meta[$this->ID][$metaKey] ?? $default;
        }

        public function updateProductMeta(string $metaKey, mixed $metaValue, ?string $objectType = null): object
        {
            unset($objectType);
            self::$meta[$this->ID][$metaKey] = $metaValue;

            return (object) [
                'object_id' => $this->ID,
                'meta_key' => $metaKey,
                'meta_value' => $metaValue,
            ];
        }
    }

    final class Order
    {
        /** @var array<int, self> */
        public static array $records = [];

        /** @var array<string, mixed> */
        private array $meta = [];

        public int $id;
        public int $parent_id;
        public int $customer_id;
        public int $user_id;
        public string $uuid;
        public string $status;
        public string $payment_status;
        public string $type;
        public string $mode;
        public string $currency;
        public string $invoice_no;
        public string $note;
        public string $payment_method;
        public string $payment_method_title;
        public string $created_at;
        public int $subtotal;
        public int $tax_total;
        public int $total_amount;
        public int $total_paid;
        public int $total_refund;
        public int $shipping_total;
        public int $shipping_tax;
        public int $tax_behavior;
        public mixed $customer;
        public mixed $latest_transaction;

        /** @var list<object|array<string, mixed>> */
        public array $transactions;

        /** @var array<string, mixed> */
        public array $config;

        /** @var list<array<string, mixed>|object> */
        public array $order_items;

        /**
         * @param array<string, mixed> $attributes
         */
        public function __construct(array $attributes = [])
        {
            $this->id = (int) ($attributes['id'] ?? 0);
            $this->parent_id = (int) ($attributes['parent_id'] ?? 0);
            $this->customer_id = (int) ($attributes['customer_id'] ?? 0);
            $this->user_id = (int) ($attributes['user_id'] ?? 0);
            $this->uuid = (string) ($attributes['uuid'] ?? 'order-' . $this->id);
            $this->status = (string) ($attributes['status'] ?? 'processing');
            $this->payment_status = (string) ($attributes['payment_status'] ?? 'paid');
            $this->type = (string) ($attributes['type'] ?? 'payment');
            $this->mode = (string) ($attributes['mode'] ?? 'live');
            $this->currency = (string) ($attributes['currency'] ?? 'USD');
            $this->invoice_no = (string) ($attributes['invoice_no'] ?? '');
            $this->note = (string) ($attributes['note'] ?? '');
            $this->payment_method = (string) ($attributes['payment_method'] ?? '');
            $this->payment_method_title = (string) ($attributes['payment_method_title'] ?? '');
            $this->created_at = (string) ($attributes['created_at'] ?? '2026-04-24 10:00:00');
            $this->subtotal = (int) ($attributes['subtotal'] ?? 0);
            $this->tax_total = (int) ($attributes['tax_total'] ?? 0);
            $this->total_amount = (int) ($attributes['total_amount'] ?? 0);
            $this->total_paid = (int) ($attributes['total_paid'] ?? 0);
            $this->total_refund = (int) ($attributes['total_refund'] ?? 0);
            $this->shipping_total = (int) ($attributes['shipping_total'] ?? 0);
            $this->shipping_tax = (int) ($attributes['shipping_tax'] ?? 0);
            $this->tax_behavior = (int) ($attributes['tax_behavior'] ?? 0);
            $this->customer = $attributes['customer'] ?? null;
            $this->latest_transaction = $attributes['latest_transaction'] ?? null;
            $this->transactions = is_array($attributes['transactions'] ?? null) ? $attributes['transactions'] : [];
            $this->config = is_array($attributes['config'] ?? null) ? $attributes['config'] : [];
            $this->order_items = $attributes['order_items'] ?? [];
            $this->meta = is_array($attributes['meta'] ?? null) ? $attributes['meta'] : [];

            if ($this->id > 0) {
                self::$records[$this->id] = $this;
            }
        }

        public static function reset(): void
        {
            self::$records = [];
        }

        public static function find(int $id): ?self
        {
            return self::$records[$id] ?? null;
        }

        public static function query(): object
        {
            return new class {
                private ?int $id = null;
                private ?int $parentId = null;
                private ?string $uuid = null;
                private ?int $customerId = null;
                /** @var list<int>|null */
                private ?array $whereInIds = null;
                private ?int $limit = null;
                private ?string $orderBy = null;
                private string $orderDirection = 'ASC';

                public function find(int $id): ?Order
                {
                    return Order::find($id);
                }

                /**
                 * @param array<string, mixed> $attributes
                 */
                public function create(array $attributes): Order
                {
                    $attributes['id'] ??= count(Order::$records) + 1;
                    $attributes['uuid'] ??= 'order-' . $attributes['id'];

                    return new Order($attributes);
                }

                public function where(string $column, mixed $value): self
                {
                    if ($column === 'id') {
                        $this->id = (int) $value;
                    }

                    if ($column === 'parent_id') {
                        $this->parentId = (int) $value;
                    }

                    if ($column === 'uuid') {
                        $this->uuid = (string) $value;
                    }

                    if ($column === 'customer_id') {
                        $this->customerId = (int) $value;
                    }

                    return $this;
                }

                /**
                 * @param array<string, mixed> $attributes
                 */
                public function update(array $attributes): int
                {
                    $updated = 0;
                    foreach ($this->get() as $order) {
                        foreach ($attributes as $key => $value) {
                            if (property_exists($order, $key)) {
                                $order->{$key} = $value;
                            }
                        }
                        ++$updated;
                    }

                    return $updated;
                }

                /**
                 * @param list<int|string> $values
                 */
                public function whereIn(string $column, array $values): self
                {
                    if ($column === 'id') {
                        $this->whereInIds = array_map('intval', $values);
                    }

                    return $this;
                }

                public function with(mixed $relations): self
                {
                    unset($relations);

                    return $this;
                }

                public function orderBy(string $column, string $direction = 'ASC'): self
                {
                    $this->orderBy = $column;
                    $this->orderDirection = strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC';

                    return $this;
                }

                public function limit(int $limit): self
                {
                    $this->limit = $limit;

                    return $this;
                }

                public function first(): ?Order
                {
                    return $this->get()[0] ?? null;
                }

                /**
                 * @return list<Order>
                 */
                public function get(): array
                {
                    $orders = array_values(array_filter(Order::$records, function (Order $order): bool {
                        if ($this->id !== null && $order->id !== $this->id) {
                            return false;
                        }

                        if ($this->parentId !== null && $order->parent_id !== $this->parentId) {
                            return false;
                        }

                        if ($this->uuid !== null && $order->uuid !== $this->uuid) {
                            return false;
                        }

                        if ($this->whereInIds !== null && ! in_array($order->id, $this->whereInIds, true)) {
                            return false;
                        }

                        return $this->customerId === null || $order->customer_id === $this->customerId;
                    }));

                    if ($this->orderBy !== null) {
                        usort($orders, function (Order $left, Order $right): int {
                            $leftValue = $left->{$this->orderBy} ?? '';
                            $rightValue = $right->{$this->orderBy} ?? '';
                            $result = $leftValue <=> $rightValue;

                            return $this->orderDirection === 'DESC' ? -$result : $result;
                        });
                    }

                    return $this->limit !== null ? array_slice($orders, 0, $this->limit) : $orders;
                }
            };
        }

        public function getMeta(string $metaKey, mixed $default = null): mixed
        {
            return $this->meta[$metaKey] ?? $default;
        }

        public function updateMeta(string $metaKey, mixed $metaValue): object
        {
            $this->meta[$metaKey] = $metaValue;

            return (object) [
                'order_id' => $this->id,
                'meta_key' => $metaKey,
                'meta_value' => $metaValue,
            ];
        }

        public function deleteMeta(string $metaKey): bool
        {
            unset($this->meta[$metaKey]);

            return true;
        }

        /**
         * @return array<string, mixed>
         */
        public function allMeta(): array
        {
            return $this->meta;
        }
    }

    final class OrderItem
    {
        /** @var list<array<string, mixed>> */
        public static array $records = [];

        public static function reset(): void
        {
            self::$records = [];
        }

        public static function query(): object
        {
            return new class {
                private ?int $orderId = null;

                /**
                 * @param array<string, mixed> $attributes
                 */
                public function create(array $attributes): object
                {
                    $attributes['id'] ??= count(OrderItem::$records) + 1;
                    OrderItem::$records[] = $attributes;

                    return (object) $attributes;
                }

                public function where(string $column, mixed $value): self
                {
                    if ($column === 'order_id') {
                        $this->orderId = (int) $value;
                    }

                    return $this;
                }

                /**
                 * @param array<string, mixed> $attributes
                 */
                public function update(array $attributes): int
                {
                    $updated = 0;
                    foreach (OrderItem::$records as $index => $record) {
                        if ($this->orderId !== null && (int) ($record['order_id'] ?? 0) !== $this->orderId) {
                            continue;
                        }

                        OrderItem::$records[$index] = array_replace($record, $attributes);
                        ++$updated;
                    }

                    return $updated;
                }
            };
        }
    }

    final class Customer
    {
        /** @var array<int, self> */
        public static array $records = [];

        public int $id;
        public int $user_id;
        public string $email;

        /**
         * @param array<string, mixed> $attributes
         */
        public function __construct(array $attributes = [])
        {
            $this->id = (int) ($attributes['id'] ?? 0);
            $this->user_id = (int) ($attributes['user_id'] ?? 0);
            $this->email = (string) ($attributes['email'] ?? '');

            if ($this->id > 0) {
                self::$records[$this->id] = $this;
            }
        }

        public static function reset(): void
        {
            self::$records = [];
        }

        public static function query(): object
        {
            return new class {
                public function find(int $id): ?Customer
                {
                    return Customer::$records[$id] ?? null;
                }
            };
        }
    }

    final class Subscription
    {
        /** @var array<int, self> */
        public static array $records = [];

        /** @var array<string, mixed> */
        private array $meta = [];

        public int $id;
        public string $uuid;
        public string $status;
        public int $parent_order_id;
        public int $customer_id;
        public ?string $vendor_subscription_id;
        public int $bill_times;
        public int $bill_count;
        public int $recurring_total;
        public int $recurring_amount;
        public int $signup_fee;
        public ?string $next_billing_date;

        /** @var list<object|array<string, mixed>> */
        public array $transactions;

        /** @var list<array<string, mixed>> */
        public array $remoteCancelCalls = [];

        public ?\WP_Error $cancelRemoteError = null;

        public mixed $cancelRemoteResult = null;

        /**
         * @param array<string, mixed> $attributes
         */
        public function __construct(array $attributes = [])
        {
            $this->id = (int) ($attributes['id'] ?? 0);
            $this->uuid = (string) ($attributes['uuid'] ?? 'subscription-' . $this->id);
            $this->status = (string) ($attributes['status'] ?? 'active');
            $this->parent_order_id = (int) ($attributes['parent_order_id'] ?? 0);
            $this->customer_id = (int) ($attributes['customer_id'] ?? 0);
            $this->vendor_subscription_id = isset($attributes['vendor_subscription_id'])
                ? (string) $attributes['vendor_subscription_id']
                : null;
            $this->bill_times = (int) ($attributes['bill_times'] ?? 0);
            $this->bill_count = (int) ($attributes['bill_count'] ?? 0);
            $this->recurring_total = (int) ($attributes['recurring_total'] ?? 0);
            $this->recurring_amount = (int) ($attributes['recurring_amount'] ?? 0);
            $this->signup_fee = (int) ($attributes['signup_fee'] ?? 0);
            $this->next_billing_date = isset($attributes['next_billing_date']) ? (string) $attributes['next_billing_date'] : null;
            $this->transactions = is_array($attributes['transactions'] ?? null) ? $attributes['transactions'] : [];
            $this->meta = is_array($attributes['meta'] ?? null) ? $attributes['meta'] : [];

            if ($this->id > 0) {
                self::$records[$this->id] = $this;
            }
        }

        /**
         * @param array<string, mixed> $args
         */
        public function cancelRemoteSubscription(array $args = []): mixed
        {
            $this->remoteCancelCalls[] = $args;
            if ($this->cancelRemoteResult !== null) {
                return $this->cancelRemoteResult;
            }
            if ($this->cancelRemoteError instanceof \WP_Error) {
                return $this->cancelRemoteError;
            }
            if ($this->status === 'canceled') {
                return new \WP_Error('subscription_already_cancelled', 'This subscription is already cancelled.');
            }

            $this->status = 'canceled';

            return ['status' => 'canceled'];
        }

        /**
         * @param array<string, mixed> $attributes
         */
        public function fill(array $attributes): self
        {
            foreach ($attributes as $key => $value) {
                if (property_exists($this, $key)) {
                    $this->{$key} = $value;
                }
            }

            return $this;
        }

        public function save(): bool
        {
            if ($this->id > 0) {
                self::$records[$this->id] = $this;
            }

            return true;
        }

        public static function reset(): void
        {
            self::$records = [];
        }

        public static function find(int $id): ?self
        {
            return self::$records[$id] ?? null;
        }

        public static function query(): object
        {
            return new class {
                private ?int $parentOrderId = null;

                public function where(string $column, mixed $value): self
                {
                    if ($column === 'parent_order_id') {
                        $this->parentOrderId = (int) $value;
                    }

                    return $this;
                }

                public function first(): ?Subscription
                {
                    foreach (Subscription::$records as $subscription) {
                        if ($this->parentOrderId === null || $subscription->parent_order_id === $this->parentOrderId) {
                            return $subscription;
                        }
                    }

                    return null;
                }
            };
        }

        public function getMeta(string $metaKey, mixed $default = null): mixed
        {
            return $this->meta[$metaKey] ?? $default;
        }

        public function updateMeta(string $metaKey, mixed $metaValue): object
        {
            $this->meta[$metaKey] = $metaValue;

            return (object) [
                'subscription_id' => $this->id,
                'meta_key' => $metaKey,
                'meta_value' => $metaValue,
            ];
        }
    }
}

namespace FluentCart\App\Modules\PaymentMethods\Core {
    final class GatewayManager
    {
        /** @var array<string, object> */
        public static array $gateways = [];

        public static function getInstance(?string $gatewayName = null): object|null
        {
            if ($gatewayName !== null) {
                return self::$gateways[$gatewayName] ?? null;
            }

            return new self();
        }

        public static function seed(string $gatewayName, object $gateway): void
        {
            self::$gateways[$gatewayName] = $gateway;
        }

        public function get(string $gatewayName): object|null
        {
            return self::$gateways[$gatewayName] ?? null;
        }

        /** @return array<string, object> */
        public function all(): array
        {
            return self::$gateways;
        }
    }
}

namespace FluentCart\App\Helpers {
    final class CartHelper
    {
        public static ?object $cart = null;

        public static function getCart(): ?object
        {
            return self::$cart;
        }
    }
}

namespace FluentCart\App\Services\Payments {
    final class PaymentHelper
    {
        public static function getCustomPaymentLink(string $orderUuid): string
        {
            return 'https://example.com/?fluent-cart=custom_checkout&order_hash=' . rawurlencode($orderUuid);
        }
    }
}
