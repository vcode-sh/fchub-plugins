<?php

declare(strict_types=1);

namespace {
    // Test shims intentionally mirror core/global WordPress APIs and shared stub state.
    // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound,WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
    if (!defined('ABSPATH')) {
        define('ABSPATH', __DIR__);
    }

    defined('FCHUB_REDSYS_VERSION') || define('FCHUB_REDSYS_VERSION', '1.0.2');
    defined('FCHUB_REDSYS_PATH') || define('FCHUB_REDSYS_PATH', dirname(__DIR__, 2) . '/');
    defined('FCHUB_REDSYS_URL') || define('FCHUB_REDSYS_URL', 'http://example.com/wp-content/plugins/fchub-redsys/');

    if (!function_exists('plugin_basename')) {
        function plugin_basename(string $file): string
        {
            return basename(dirname($file)) . '/' . basename($file);
        }
    }

    if (!class_exists('WP_Error')) {
        class WP_Error
        {
            public function __construct(
                public string $code = '',
                public string $message = '',
                public mixed $data = null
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

    function fchub_redsys_test_site_base_url(): string
    {
        return rtrim((string) ($GLOBALS['_fchub_redsys_test_site_url'] ?? 'https://example.com'), '/');
    }

    if (!function_exists('__')) {
        function __(string $text, string $domain = ''): string
        {
            unset($domain);

            return $text;
        }
    }

    if (!function_exists('esc_html__')) {
        function esc_html__(string $text, string $domain = ''): string
        {
            unset($domain);

            return esc_html($text);
        }
    }

    if (!function_exists('esc_html')) {
        function esc_html(string $text): string
        {
            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }

    if (!function_exists('esc_attr')) {
        function esc_attr(string $text): string
        {
            return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
    }

    if (!function_exists('plugin_dir_path')) {
        function plugin_dir_path(string $file): string
        {
            return dirname($file) . '/';
        }
    }

    if (!function_exists('plugin_dir_url')) {
        function plugin_dir_url(string $file): string
        {
            return fchub_redsys_test_site_base_url() . '/wp-content/plugins/' . basename(dirname($file)) . '/';
        }
    }

    if (!function_exists('add_action')) {
        function add_action(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            $GLOBALS['_fchub_redsys_test_actions'][$hook][] = [
                'callback' => $callback,
                'priority' => $priority,
                'accepted_args' => $acceptedArgs,
            ];
        }
    }

    if (!function_exists('add_filter')) {
        function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
        {
            $GLOBALS['_fchub_redsys_test_filters'][$hook][] = [
                'callback' => $callback,
                'priority' => $priority,
                'accepted_args' => $acceptedArgs,
            ];
        }
    }

    if (!function_exists('apply_filters')) {
        function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
        {
            $callbacks = $GLOBALS['_fchub_redsys_test_filters'][$hook] ?? [];
            usort(
                $callbacks,
                static fn (array $left, array $right): int => ($left['priority'] ?? 10) <=> ($right['priority'] ?? 10)
            );

            foreach ($callbacks as $callback) {
                $acceptedArgs = (int) ($callback['accepted_args'] ?? 1);
                $callArgs = array_slice(array_merge([$value], $args), 0, max(1, $acceptedArgs));
                $value = $callback['callback'](...$callArgs);
            }

            return $value;
        }
    }

    if (!function_exists('do_action')) {
        function do_action(string $hook, mixed ...$args): void
        {
            $callbacks = $GLOBALS['_fchub_redsys_test_actions'][$hook] ?? [];
            usort(
                $callbacks,
                static fn (array $left, array $right): int => ($left['priority'] ?? 10) <=> ($right['priority'] ?? 10)
            );

            foreach ($callbacks as $callback) {
                $acceptedArgs = (int) ($callback['accepted_args'] ?? 1);
                $callback['callback'](...array_slice($args, 0, max(0, $acceptedArgs)));
            }
        }
    }

    if (!function_exists('as_has_scheduled_action')) {
        /**
         * @param array<string, mixed> $args
         */
        function as_has_scheduled_action(string $hook, array $args = [], string $group = ''): int|bool
        {
            foreach (($GLOBALS['_fchub_redsys_test_scheduled_actions'] ?? []) as $actionId => $action) {
                if (($action['hook'] ?? '') !== $hook) {
                    continue;
                }

                if (($action['group'] ?? '') !== $group) {
                    continue;
                }

                if (($action['args'] ?? []) !== $args) {
                    continue;
                }

                if (($action['status'] ?? 'pending') !== 'pending') {
                    continue;
                }

                return (int) $actionId;
            }

            return false;
        }
    }

    if (!function_exists('as_next_scheduled_action')) {
        /**
         * @param array<string, mixed> $args
         */
        function as_next_scheduled_action(string $hook, array $args = [], string $group = ''): int|bool
        {
            foreach (($GLOBALS['_fchub_redsys_test_scheduled_actions'] ?? []) as $action) {
                if (($action['hook'] ?? '') !== $hook) {
                    continue;
                }

                if (($action['group'] ?? '') !== $group) {
                    continue;
                }

                if (($action['args'] ?? []) !== $args) {
                    continue;
                }

                if (($action['status'] ?? 'pending') !== 'pending') {
                    continue;
                }

                return (int) ($action['timestamp'] ?? 0);
            }

            return false;
        }
    }

    if (!function_exists('as_schedule_single_action')) {
        /**
         * @param array<string, mixed> $args
         */
        function as_schedule_single_action(
            int $timestamp,
            string $hook,
            array $args = [],
            string $group = '',
            bool $unique = false,
            int $priority = 10
        ): int {
            if ($unique) {
                $existing = as_has_scheduled_action($hook, $args, $group);

                if ($existing !== false) {
                    return (int) $existing;
                }
            }

            $actionId = (int) ($GLOBALS['_fchub_redsys_test_action_scheduler_next_id'] ?? 1);
            $GLOBALS['_fchub_redsys_test_action_scheduler_next_id'] = $actionId + 1;
            $GLOBALS['_fchub_redsys_test_scheduled_actions'][$actionId] = [
                'timestamp' => $timestamp,
                'hook' => $hook,
                'args' => $args,
                'group' => $group,
                'priority' => $priority,
                'status' => 'pending',
            ];

            return $actionId;
        }
    }

    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field(string $text): string
        {
            return trim(wp_strip_all_tags($text));
        }
    }

    if (!function_exists('wp_strip_all_tags')) {
        function wp_strip_all_tags(string $text): string
        {
            return (string) preg_replace('/<[^>]+>/', '', $text);
        }
    }

    if (!function_exists('wp_unslash')) {
        function wp_unslash(mixed $value): mixed
        {
            return $value;
        }
    }

    if (!function_exists('sanitize_url')) {
        function sanitize_url(string $url): string
        {
            return trim($url);
        }
    }

    if (!function_exists('esc_url')) {
        function esc_url(string $url): string
        {
            return esc_attr($url);
        }
    }

    if (!function_exists('site_url')) {
        function site_url(string $path = '/'): string
        {
            $base = fchub_redsys_test_site_base_url();
            $path = trim($path);

            if ($path === '' || $path === '/') {
                return $base . '/';
            }

            return $base . '/' . ltrim($path, '/');
        }
    }

    if (!function_exists('wp_salt')) {
        function wp_salt(string $scheme = 'auth'): string
        {
            unset($scheme);

            return (string) ($GLOBALS['_fchub_redsys_test_wp_salt'] ?? 'fchub-redsys-test-salt');
        }
    }

    if (!function_exists('add_query_arg')) {
        /**
         * @param array<string, scalar|null> $query
         */
        function add_query_arg(array $query, string $url): string
        {
            $parts = wp_parse_url($url);
            $existing = [];

            if (isset($parts['query']) && $parts['query'] !== '') {
                parse_str($parts['query'], $existing);
            }

            $merged = array_merge($existing, $query);
            $queryString = http_build_query($merged);

            $scheme = isset($parts['scheme']) ? $parts['scheme'] . '://' : '';
            $host = $parts['host'] ?? '';
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $path = $parts['path'] ?? '';
            $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

            $baseUrl = $scheme . $host . $port . $path;

            return $queryString === '' ? $baseUrl . $fragment : $baseUrl . '?' . $queryString . $fragment;
        }
    }

    if (!function_exists('wp_parse_url')) {
        /**
         * @return array<string, int|string>|string|int|null|false
         */
        function wp_parse_url(string $url, int $component = -1): array|string|int|null|false
        {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- PHPUnit stub mirrors the core wrapper for test URLs.
            return parse_url($url, $component);
        }
    }

    if (!function_exists('wp_sanitize_redirect')) {
        function wp_sanitize_redirect(string $location): string
        {
            return $location;
        }
    }

    if (!function_exists('status_header')) {
        function status_header(int $statusCode): bool
        {
            $GLOBALS['_fchub_redsys_last_status_header'] = $statusCode;

            return true;
        }
    }

    if (!function_exists('wp_die')) {
        /**
         * @param array<string, mixed> $args
         */
        function wp_die(string $message = '', string $title = '', array $args = []): void
        {
            $statusCode = (int) ($args['response'] ?? 500);
            $GLOBALS['_fchub_redsys_last_wp_die'] = [
                'message' => $message,
                'title' => $title,
                'status_code' => $statusCode,
            ];

            if (($GLOBALS['_fchub_redsys_throw_redirects'] ?? true) === false) {
                return;
            }

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double preserves raw payload for exception assertions.
            throw new \FChubRedsys\Tests\Support\WpDieException($message, $title, $statusCode);
        }
    }

    if (!function_exists('wp_safe_redirect')) {
        function wp_safe_redirect(string $location, int $statusCode = 302): bool
        {
            $GLOBALS['_fchub_redsys_last_redirect'] = [
                'location' => $location,
                'status_code' => $statusCode,
            ];

            if (($GLOBALS['_fchub_redsys_throw_redirects'] ?? true) === false) {
                return true;
            }

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double preserves raw payload for exception assertions.
            throw new \FChubRedsys\Tests\Support\WpRedirectException($location, $statusCode);
        }
    }

    if (!function_exists('wp_send_json')) {
        function wp_send_json(mixed $response, int $statusCode = 200): void
        {
            $GLOBALS['_fchub_redsys_last_json_response'] = [
                'payload' => $response,
                'status_code' => $statusCode,
            ];

            if (($GLOBALS['_fchub_redsys_throw_json'] ?? true) === false) {
                return;
            }

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double preserves raw payload for exception assertions.
            throw new \FChubRedsys\Tests\Support\WpJsonResponseException($response, $statusCode);
        }
    }

    if (!function_exists('wp_kses')) {
        /**
         * @param array<string, mixed> $allowedHtml
         */
        function wp_kses(string $content, array $allowedHtml): string
        {
            unset($allowedHtml);

            return $content;
        }
    }

    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool
        {
            unset($capability);

            return (bool) ($GLOBALS['_fchub_redsys_test_current_user_can'] ?? true);
        }
    }

    if (!function_exists('is_admin')) {
        function is_admin(): bool
        {
            return (bool) ($GLOBALS['_fchub_redsys_test_is_admin'] ?? true);
        }
    }

    if (!function_exists('get_option')) {
        function get_option(string $option, mixed $default = false): mixed
        {
            return $GLOBALS['_fchub_redsys_test_options'][$option] ?? $default;
        }
    }

    if (!function_exists('add_option')) {
        function add_option(
            string $option,
            mixed $value = '',
            string $deprecated = '',
            bool|string $autoload = 'yes'
        ): bool {
            unset($deprecated, $autoload);

            if (array_key_exists($option, $GLOBALS['_fchub_redsys_test_options'] ?? [])) {
                return false;
            }

            $GLOBALS['_fchub_redsys_test_options'][$option] = $value;

            return true;
        }
    }

    if (!function_exists('update_option')) {
        function update_option(string $option, mixed $value, bool $autoload = true): bool
        {
            unset($autoload);

            $GLOBALS['_fchub_redsys_test_options'][$option] = $value;

            return true;
        }
    }

    if (!function_exists('delete_option')) {
        function delete_option(string $option): bool
        {
            unset($GLOBALS['_fchub_redsys_test_options'][$option]);

            return true;
        }
    }

    if (!function_exists('is_wp_error')) {
        function is_wp_error(mixed $thing): bool
        {
            return $thing instanceof WP_Error;
        }
    }

    if (!function_exists('wp_remote_get')) {
        /**
         * @param array<string, mixed> $args
         * @return array{
         *     response: array{code: int},
         *     body: string|false
         * }|WP_Error
         */
        function wp_remote_get(string $url, array $args = []): array|WP_Error
        {
            $GLOBALS['_fchub_redsys_last_wp_remote_get'] = [
                'url' => $url,
                'args' => $args,
            ];

            $response = $GLOBALS['_fchub_redsys_test_wp_remote_get_response'] ?? null;

            if ($response instanceof WP_Error) {
                return $response;
            }

            if (is_array($response)) {
                return $response;
            }

            return [
                'response' => ['code' => 405],
                'body' => wp_json_encode(['error' => 'Method not allowed']),
            ];
        }
    }

    if (!function_exists('wp_remote_retrieve_response_code')) {
        /**
         * @param array{
         *     response: array{code: int},
         *     body?: string|false
         * }|WP_Error $response
         */
        function wp_remote_retrieve_response_code(array|WP_Error $response): int
        {
            if ($response instanceof WP_Error) {
                return 0;
            }

            return (int) ($response['response']['code'] ?? 0);
        }
    }

    if (!function_exists('wp_remote_retrieve_body')) {
        /**
         * @param array{
         *     response?: array{code: int},
         *     body?: string|false
         * }|WP_Error $response
         */
        function wp_remote_retrieve_body(array|WP_Error $response): string
        {
            if ($response instanceof WP_Error) {
                return '';
            }

            return (string) ($response['body'] ?? '');
        }
    }

    if (!function_exists('wp_json_encode')) {
        function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false
        {
            return json_encode($value, $flags, $depth);
        }
    }

    if (!function_exists('fluent_cart_add_log')) {
        /**
         * @param array<string, mixed> $context
         */
        function fluent_cart_add_log(string $title, string $content, string $status, array $context = []): void
        {
            $GLOBALS['_fchub_redsys_test_logs'][] = [
                'title' => $title,
                'content' => $content,
                'status' => $status,
                'context' => $context,
            ];
        }
    }
}

namespace FChubRedsys\Tests\Support {
    final class WpJsonResponseException extends \RuntimeException
    {
        public function __construct(
            public readonly mixed $payload,
            public readonly int $statusCode
        ) {
            parent::__construct('wp_send_json intercepted.');
        }
    }

    final class WpRedirectException extends \RuntimeException
    {
        public function __construct(
            public readonly string $location,
            public readonly int $statusCode
        ) {
            parent::__construct('wp_safe_redirect intercepted.');
        }
    }

    final class WpDieException extends \RuntimeException
    {
        public function __construct(
            string $message,
            public readonly string $title,
            public readonly int $statusCode
        ) {
            parent::__construct($message);
        }
    }
}

namespace FluentCart\Api {
    final class CurrencySettings
    {
        public static function get(string $key): string
        {
            unset($key);

            return (string) ($GLOBALS['_fchub_redsys_test_currency'] ?? 'EUR');
        }
    }

    final class StoreSettings
    {
        public function get(string $key): string
        {
            unset($key);

            return (string) ($GLOBALS['_fchub_redsys_test_order_mode'] ?? 'test');
        }

        public function getCustomerProfilePage(): string
        {
            $base = (string) (
                $GLOBALS['_fchub_redsys_test_customer_order_url_base']
                ?? 'https://shop.example.com/account/order/'
            );

            return rtrim(dirname(rtrim($base, '/')), '/') . '/';
        }
    }
}

namespace FluentCart\App\Helpers {
    final class Status
    {
        public const TRANSACTION_SUCCEEDED = 'succeeded';
        public const TRANSACTION_FAILED = 'failed';
        public const TRANSACTION_PENDING = 'pending';
        public const TRANSACTION_TYPE_CHARGE = 'charge';
        public const PAYMENT_PAID = 'paid';
        public const ORDER_COMPLETED = 'completed';
        public const SUBSCRIPTION_PENDING = 'pending';
        public const SUBSCRIPTION_INTENDED = 'intended';
        public const SUBSCRIPTION_ACTIVE = 'active';
        public const SUBSCRIPTION_TRIALING = 'trialing';
        public const SUBSCRIPTION_AUTHENTICATED = 'authenticated';
        public const SUBSCRIPTION_CREATED = 'created';
        public const SUBSCRIPTION_FAILING = 'failing';
        public const SUBSCRIPTION_EXPIRED = 'expired';
        public const SUBSCRIPTION_CANCELED = 'canceled';
        public const SUBSCRIPTION_COMPLETED = 'completed';
    }
}

namespace FluentCart\App\Events\Subscription {
    final class SubscriptionActivated
    {
        /**
         * @param array<string, mixed> $meta
         */
        public function __construct(
            public object $subscription,
            public ?object $order = null,
            public ?object $customer = null,
            public array $meta = []
        ) {
        }

        public function dispatch(): void
        {
            $GLOBALS['_fchub_redsys_test_subscription_activated_events'][] = $this->toArray();
            do_action('fluent_cart/subscription_activated', $this->toArray());
        }

        /**
         * @return array{subscription: object, order: object|null, customer: object|null, meta: array<string, mixed>}
         */
        public function toArray(): array
        {
            return [
                'subscription' => $this->subscription,
                'order' => $this->order,
                'customer' => $this->customer,
                'meta' => $this->meta,
            ];
        }
    }
}

namespace FluentCart\App\Modules\PaymentMethods\Core {
    abstract class AbstractSubscriptionModule
    {
        /**
         * @param mixed $vendorSubscriptionId
         * @param array<string, mixed> $args
         * @return mixed
         */
        public function cancel($vendorSubscriptionId, $args = [])
        {
            return null;
        }

        /**
         * @param \FluentCart\App\Models\Subscription $subscriptionModel
         * @return mixed
         */
        public function reSyncSubscriptionFromRemote(\FluentCart\App\Models\Subscription $subscriptionModel)
        {
            return $subscriptionModel;
        }
    }

    abstract class BaseGatewaySettings
    {
        /** @var array<string, string> */
        public array $settings;

        public string $methodHandler = '';

        public function __construct()
        {
            $this->settings = static::getDefaults();
        }

        /**
         * @param mixed $key
         * @return mixed
         */
        abstract public function get($key = '');

        abstract public function getMode(): string;

        abstract public function isActive(): bool;

        /**
         * @return array<string, string>
         */
        abstract public static function getDefaults(): array;
    }

    abstract class AbstractPaymentGateway
    {
        public ?AbstractSubscriptionModule $subscriptions = null;

        public function __construct(
            public BaseGatewaySettings $settings,
            ?AbstractSubscriptionModule $subscriptions = null
        )
        {
            $this->subscriptions = $subscriptions;
        }

        public function isEnabled(): bool
        {
            return $this->settings->get('is_active') === 'yes';
        }

        /**
         * @param array<string, mixed> $data
         * @return array{isValid: bool, reason?: string}
         */
        public function validatePaymentMethod($data): array
        {
            $isZeroPayment = (bool) ($data['isZeroPayment'] ?? false);
            if (!$this->isEnabled() && !$isZeroPayment) {
                return [
                    'isValid' => false,
                    'reason' => 'Selected payment method is not active!',
                ];
            }

            return [
                'isValid' => true,
            ];
        }

        protected function shouldChargeSubscriptionAsOneTime(\FluentCart\App\Services\Payments\PaymentInstance $paymentInstance): bool
        {
            return (bool) ($GLOBALS['_fchub_redsys_test_charge_sub_as_onetime'] ?? false);
        }

        public static function getCancelUrl(): string
        {
            return (string) (
                $GLOBALS['_fchub_redsys_test_cancel_url']
                ?? 'https://example.com/checkout/'
            );
        }

        /**
         * @param array<string, mixed> $transactionData
         */
        protected function updateOrderDataByOrder(
            object $order,
            array $transactionData,
            ?object $transaction = null
        ): void {
            $GLOBALS['_fchub_redsys_gateway_updates'][] = [
                'order_id' => $order->id ?? null,
                'transaction_uuid' => $transaction->uuid ?? null,
                'transaction_data' => $transactionData,
            ];

            if ($transaction !== null) {
                foreach ($transactionData as $field => $value) {
                    $transaction->{$field} = $value;
                }

                if (method_exists($transaction, 'save')) {
                    $transaction->save();
                }
            }

            if (array_key_exists('status', $transactionData)) {
                $order->payment_status = $transactionData['status'];
            }

            if (method_exists($order, 'save')) {
                $order->save();
            }
        }
    }
}

namespace FluentCart\App\Models {
    /**
     * Mimics FluentCart's ORM Collection (iterable object, NOT a plain PHP array).
     *
     * @implements \IteratorAggregate<int, object>
     */
    final class StubCollection implements \IteratorAggregate, \Countable
    {
        /** @param list<object> $items */
        public function __construct(private array $items)
        {
        }

        /** @return \ArrayIterator<int, object> */
        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->items);
        }

        public function count(): int
        {
            return count($this->items);
        }

        /** @return list<object> */
        public function all(): array
        {
            return $this->items;
        }
    }

    final class InMemoryQuery
    {
        /** @param list<object> $records */
        public function __construct(private array $records)
        {
        }

        public function where(string $field, mixed $operatorOrValue, mixed $value = null): self
        {
            $hasOperator = func_num_args() >= 3;
            $operator = $hasOperator ? (string) $operatorOrValue : '=';
            $expected = $hasOperator ? $value : $operatorOrValue;

            $this->records = array_values(array_filter(
                $this->records,
                static function (object $record) use ($field, $operator, $expected): bool {
                    $actual = self::readAttribute($record, $field);

                    if ($operator === '>') {
                        return is_numeric($actual) && is_numeric($expected) && (float) $actual > (float) $expected;
                    }

                    if ($operator === '>=' ) {
                        return is_numeric($actual) && is_numeric($expected) && (float) $actual >= (float) $expected;
                    }

                    if ($operator === '<') {
                        return is_numeric($actual) && is_numeric($expected) && (float) $actual < (float) $expected;
                    }

                    if ($operator === '!=' || $operator === '<>') {
                        return $actual !== $expected;
                    }

                    if ($actual === $expected) {
                        return true;
                    }

                    return (is_int($actual) || is_string($actual))
                        && (is_int($expected) || is_string($expected))
                        && (string) $actual === (string) $expected;
                }
            ));

            return $this;
        }

        /**
         * @param array<int, mixed> $values
         */
        public function whereIn(string $field, array $values): self
        {
            $this->records = array_values(array_filter(
                $this->records,
                static function (object $record) use ($field, $values): bool {
                    $actual = self::readAttribute($record, $field);

                    return in_array($actual, $values, true);
                }
            ));

            return $this;
        }

        /**
         * @param array<int, mixed> $values
         */
        public function whereNotIn(string $field, array $values): self
        {
            $this->records = array_values(array_filter(
                $this->records,
                static function (object $record) use ($field, $values): bool {
                    $actual = self::readAttribute($record, $field);

                    return !in_array($actual, $values, true);
                }
            ));

            return $this;
        }

        /**
         * @param array<int, string>|string $relations
         */
        public function with(array|string $relations): self
        {
            unset($relations);

            return $this;
        }

        public function orderBy(string $field, string $direction = 'asc'): self
        {
            $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

            usort($this->records, static function (object $left, object $right) use ($field, $direction): int {
                $leftValue = self::readAttribute($left, $field);
                $rightValue = self::readAttribute($right, $field);

                if ($leftValue === $rightValue) {
                    return 0;
                }

                $comparison = $leftValue <=> $rightValue;

                return $direction === 'desc' ? -$comparison : $comparison;
            });

            return $this;
        }

        public function latest(string $field = 'id'): self
        {
            return $this->orderBy($field, 'desc');
        }

        public function limit(int $limit): self
        {
            $this->records = array_slice($this->records, 0, max(0, $limit));

            return $this;
        }

        public function first(): ?object
        {
            return $this->records[0] ?? null;
        }

        public function get(): StubCollection
        {
            return new StubCollection(array_values($this->records));
        }

        private static function readAttribute(object $record, string $field): mixed
        {
            if (method_exists($record, 'getAttribute')) {
                return $record->getAttribute($field);
            }

            return $record->{$field} ?? null;
        }
    }

    #[\AllowDynamicProperties]
    class StubModel
    {
        public int $saveCount = 0;

        /**
         * @param array<string, mixed> $attributes
         */
        public function __construct(array $attributes = [])
        {
            foreach ($attributes as $field => $value) {
                $this->{$field} = $value;
            }
        }

        public function getAttribute(string $field): mixed
        {
            return $this->{$field} ?? null;
        }

        public function save(): void
        {
            $this->saveCount++;
        }
    }

    #[\AllowDynamicProperties]
    final class Cart extends StubModel
    {
        /** @var list<object> */
        private static array $records = [];

        /**
         * @param list<object> $records
         */
        public static function seedRecords(array $records): void
        {
            self::$records = $records;
        }

        public static function resetRecords(): void
        {
            self::$records = [];
        }

        public static function query(): InMemoryQuery
        {
            return new InMemoryQuery(self::$records);
        }
    }

    #[\AllowDynamicProperties]
    final class Order extends StubModel
    {
        /** @var list<object> */
        private static array $records = [];

        /**
         * @param list<object> $records
         */
        public static function seedRecords(array $records): void
        {
            self::$records = $records;
        }

        public static function resetRecords(): void
        {
            self::$records = [];
        }

        public static function query(): InMemoryQuery
        {
            return new InMemoryQuery(self::$records);
        }
    }

    #[\AllowDynamicProperties]
    final class OrderTransaction extends StubModel
    {
        /** @var list<object> */
        private static array $records = [];

        /**
         * @param list<object> $records
         */
        public static function seedRecords(array $records): void
        {
            self::$records = $records;
        }

        public static function resetRecords(): void
        {
            self::$records = [];
        }

        public static function query(): InMemoryQuery
        {
            return new InMemoryQuery(self::$records);
        }
    }

    #[\AllowDynamicProperties]
    class Subscription extends StubModel
    {
        /** @var list<object> */
        private static array $records = [];

        public int|string|null $id = null;

        public ?string $status = null;

        public ?string $current_payment_method = null;

        public ?string $vendor_subscription_id = null;

        public ?string $next_billing_date = null;

        /** @var array<string, mixed> */
        public array $meta = [];

        /**
         * @param list<object> $records
         */
        public static function seedRecords(array $records): void
        {
            self::$records = $records;
        }

        public static function resetRecords(): void
        {
            self::$records = [];
        }

        public static function query(): InMemoryQuery
        {
            return new InMemoryQuery(self::$records);
        }

        public function getMeta(string $metaKey, mixed $default = null): mixed
        {
            return $this->meta[$metaKey] ?? $default;
        }

        public function updateMeta(string $metaKey, mixed $metaValue): void
        {
            $this->meta[$metaKey] = $metaValue;
        }

        public function addLog(string $title, string $description = '', string $type = 'info'): void
        {
            $GLOBALS['_fchub_redsys_test_subscription_logs'][] = [
                'subscription_id' => $this->id ?? null,
                'title' => $title,
                'description' => $description,
                'type' => $type,
            ];
        }

        public function guessNextBillingDate(): string
        {
            return (string) ($this->next_billing_date ?? '2026-04-24 07:00:00');
        }

        public function getLatestTransaction(): ?object
        {
            $subscriptionId = $this->id ?? null;

            if ($subscriptionId === null) {
                return null;
            }

            return OrderTransaction::query()
                ->where('subscription_id', $subscriptionId)
                ->latest('id')
                ->first();
        }
    }
}

namespace FluentCart\App\Modules\Subscriptions\Services {
    use FluentCart\App\Helpers\Status;
    use FluentCart\App\Models\OrderTransaction;
    use FluentCart\App\Models\Subscription;

    final class SubscriptionService
    {
        /**
         * @param array<string, mixed> $transactionData
         * @param array<string, mixed> $subscriptionUpdateArgs
         * @return array<string, mixed>
         */
        public static function recordRenewalPayment(
            array $transactionData,
            ?object $subscriptionModel = null,
            array $subscriptionUpdateArgs = []
        ): array {
            $GLOBALS['_fchub_redsys_test_recorded_renewals'][] = [
                'transaction_data' => $transactionData,
                'subscription' => $subscriptionModel,
                'subscription_update_args' => $subscriptionUpdateArgs,
            ];

            return [
                'transaction_data' => $transactionData,
                'subscription' => $subscriptionModel,
                'subscription_update_args' => $subscriptionUpdateArgs,
            ];
        }

        /**
         * @param array<string, mixed> $subscriptionUpdateArgs
         */
        public static function syncSubscriptionStates(Subscription $subscriptionModel, array $subscriptionUpdateArgs = []): Subscription
        {
            if (!array_key_exists('bill_count', $subscriptionUpdateArgs)) {
                $subscriptionUpdateArgs['bill_count'] = self::countPaidBills($subscriptionModel);
            }

            $billTimes = (int) ($subscriptionModel->bill_times ?? 0);
            if ($billTimes > 0 && (int) $subscriptionUpdateArgs['bill_count'] >= $billTimes) {
                $subscriptionUpdateArgs['status'] = Status::SUBSCRIPTION_COMPLETED;
                $subscriptionUpdateArgs['next_billing_date'] = null;
            } elseif (
                !array_key_exists('next_billing_date', $subscriptionUpdateArgs)
                && empty($subscriptionModel->next_billing_date)
            ) {
                $subscriptionUpdateArgs['next_billing_date'] = $subscriptionModel->guessNextBillingDate();
            }

            foreach ($subscriptionUpdateArgs as $key => $value) {
                if ($key === 'meta' && is_array($value)) {
                    foreach ($value as $metaKey => $metaValue) {
                        $subscriptionModel->updateMeta((string) $metaKey, $metaValue);
                    }

                    continue;
                }

                $subscriptionModel->{$key} = $value;
            }

            $subscriptionModel->save();
            $GLOBALS['_fchub_redsys_test_synced_subscriptions'][] = [
                'subscription' => $subscriptionModel,
                'subscription_update_args' => $subscriptionUpdateArgs,
            ];

            return $subscriptionModel;
        }

        private static function countPaidBills(Subscription $subscriptionModel): int
        {
            $billsCount = 0;
            $subscriptionId = $subscriptionModel->id ?? null;

            foreach (OrderTransaction::query()->where('subscription_id', $subscriptionId)->get() as $transaction) {
                if (
                    ($transaction->transaction_type ?? '') === Status::TRANSACTION_TYPE_CHARGE
                    && ($transaction->status ?? '') === Status::TRANSACTION_SUCCEEDED
                    && (int) ($transaction->total ?? 0) > 0
                ) {
                    $billsCount++;
                }
            }

            $earlyPaymentHistory = $subscriptionModel->getMeta('early_payment_history', []);
            if (!is_array($earlyPaymentHistory)) {
                return $billsCount;
            }

            foreach ($earlyPaymentHistory as $earlyPayment) {
                if (!is_array($earlyPayment)) {
                    continue;
                }

                $paidCount = (int) ($earlyPayment['count'] ?? 1);
                if ($paidCount > 1) {
                    $billsCount += $paidCount - 1;
                }
            }

            return $billsCount;
        }
    }
}

namespace FluentCart\App\Services\Payments {
    final class PaymentHelper
    {
        public function __construct(private readonly string $gatewaySlug)
        {
        }

        /**
         * @return array{listener_url: string}
         */
        public function listenerUrl(): array
        {
            return [
                'listener_url' => (string) (
                    $GLOBALS['_fchub_redsys_test_listener_url']
                    ?? 'https://shop.example.com/?fluent-cart=fct_payment_listener_ipn&method=redsys'
                ),
            ];
        }

        public function successUrl(string $transactionHash): string
        {
            $base = (string) (
                $GLOBALS['_fchub_redsys_test_success_url_base']
                ?? 'https://example.com/receipt/'
            );

            return $base . '?method=redsys&trx_hash=' . rawurlencode($transactionHash);
        }

        public static function getCustomPaymentLink(string $orderHash): string
        {
            return add_query_arg([
                'fluent-cart' => 'custom_checkout',
                'order_hash' => $orderHash,
            ], site_url('/'));
        }
    }

    final class PaymentInstance
    {
        public function __construct(
            public object $order,
            public object $transaction,
            public ?object $subscription = null
        ) {
        }
    }
}

// phpcs:enable
