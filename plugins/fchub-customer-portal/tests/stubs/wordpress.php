<?php

declare(strict_types=1);

function is_user_logged_in(): bool
{
    return ($GLOBALS['fchub_cp_test_user_id'] ?? 0) > 0;
}

function get_current_user_id(): int
{
    return $GLOBALS['fchub_cp_test_user_id'] ?? 0;
}

// Tests own and reset these globals; filters are ordered lists of callables per hook.
function __($text, $domain = 'default'): string
{
    return $GLOBALS['fchub_cp_test_translations'][$text] ?? $text;
}

function esc_html($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
}

function esc_attr($text): string
{
    return esc_html($text);
}

function esc_html__($text, $domain = 'default'): string
{
    return esc_html(__($text, $domain));
}

function esc_attr__($text, $domain = 'default'): string
{
    return esc_attr(__($text, $domain));
}

function esc_url($url): string
{
    $url = trim((string) $url);
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if ($scheme === false || ($scheme !== null && !in_array(strtolower($scheme), ['http', 'https', 'mailto', 'tel', 'ftp'], true))) {
        return '';
    }
    return str_replace("'", '&#039;', str_replace('&', '&#038;', str_replace(['<', '>', '"', "\r", "\n"], '', $url)));
}

function wp_kses($html, $allowedHtml, $allowedProtocols = []): string
{
    if (is_string($allowedHtml)) {
        return wp_kses_post($html);
    }
    $tags = implode('', array_map(static fn ($tag) => '<' . $tag . '>', array_keys($allowedHtml)));
    $html = strip_tags($html, $tags);
    return preg_replace_callback('/<([a-z][a-z0-9]*)\b([^>]*)>/i', static function ($match) use ($allowedHtml) {
        $attributes = '';
        preg_match_all('/([a-z_:][-a-z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\x27([^\x27]*)\x27|([^\s>]+))/i', $match[2], $matches, PREG_SET_ORDER);
        foreach ($matches as $attribute) {
            $name = strtolower($attribute[1]);
            if (!isset($allowedHtml[strtolower($match[1])][$name]) || str_starts_with($name, 'on')) {
                continue;
            }
            $value = html_entity_decode($attribute[2] !== '' ? $attribute[2] : ($attribute[3] !== '' ? $attribute[3] : ($attribute[4] ?? '')), ENT_QUOTES);
            $value = in_array($name, ['href', 'src'], true) ? esc_url($value) : esc_attr($value);
            $attributes .= ' ' . $name . '="' . $value . '"';
        }
        return '<' . $match[1] . $attributes . '>';
    }, $html) ?? '';
}

function wp_kses_post($html): string
{
    return wp_kses($html, [
        'a' => ['href' => true, 'title' => true, 'class' => true],
        'p' => ['class' => true], 'span' => ['class' => true],
        'strong' => [], 'em' => [], 'b' => [], 'i' => [], 'br' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'div' => ['class' => true],
    ]);
}

function home_url($path = '', $scheme = null): string
{
    return rtrim($GLOBALS['fchub_cp_test_home_url'] ?? 'https://example.test', '/') . '/' . ltrim($path, '/');
}

function get_option($option, $default = false): mixed
{
    return $GLOBALS['fchub_cp_test_options'][$option] ?? $default;
}

function wp_timezone(): DateTimeZone
{
    return new DateTimeZone($GLOBALS['fchub_cp_test_timezone'] ?? 'UTC');
}

function wp_date($format, $timestamp = null, $timezone = null): string
{
    return (new DateTimeImmutable('@' . ($timestamp ?? time())))->setTimezone($timezone ?? wp_timezone())->format($format);
}

function wp_unique_id($prefix = ''): string
{
    $GLOBALS['fchub_cp_test_unique_id'] = ($GLOBALS['fchub_cp_test_unique_id'] ?? 0) + 1;
    return $prefix . $GLOBALS['fchub_cp_test_unique_id'];
}

function wp_parse_url($url, $component = -1): mixed
{
    return parse_url($url, $component);
}

function sanitize_html_class($class, $fallback = ''): string
{
    $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', preg_replace('/%[a-fA-F0-9]{2}/', '', $class));
    return $sanitized === '' && $fallback !== '' ? sanitize_html_class($fallback) : $sanitized;
}

function add_query_arg($key, $value = null, $url = null): string
{
    $args = is_array($key) ? $key : [$key => $value];
    $url = is_array($key) ? ($value ?? '') : ($url ?? '');
    $fragment = '';
    if (str_contains($url, '#')) {
        [$url, $fragment] = explode('#', $url, 2);
        $fragment = '#' . $fragment;
    }
    [$base, $query] = array_pad(explode('?', $url, 2), 2, '');
    parse_str($query, $values);
    foreach ($args as $name => $argument) {
        if ($argument === false || $argument === null) {
            unset($values[$name]);
        } else {
            $values[$name] = $argument;
        }
    }
    $query = http_build_query($values, '', '&', PHP_QUERY_RFC3986);
    return $base . ($query === '' ? '' : '?' . $query) . $fragment;
}

function remove_query_arg($key, $url = ''): string
{
    return add_query_arg(array_fill_keys((array) $key, false), $url);
}

function wp_logout_url($redirect = ''): string
{
    return add_query_arg(['action' => 'logout', 'redirect_to' => $redirect ?: null], home_url('wp-login.php'));
}

function apply_filters($hook, $value, ...$args): mixed
{
    foreach ($GLOBALS['fchub_cp_test_filters'][$hook] ?? [] as $callback) {
        $value = $callback($value, ...$args);
    }
    return $value;
}

function wp_unslash($value): mixed
{
    return is_array($value) ? array_map('wp_unslash', $value) : (is_string($value) ? stripslashes($value) : $value);
}

function get_queried_object_id(): int
{
    return $GLOBALS['fchub_cp_test_page_id'] ?? 0;
}

function wp_get_current_user(): object
{
    return $GLOBALS['fchub_cp_test_current_user'] ?? (object) [
        'ID' => get_current_user_id(), 'display_name' => '', 'user_email' => '',
    ];
}


function add_action($hook, $callback, $priority = 10, $acceptedArgs = 1): bool
{
    $GLOBALS['fchub_cp_test_actions'][$hook][] = ['callback' => $callback, 'priority' => $priority, 'accepted_args' => $acceptedArgs];
    return true;
}

function wp_register_script($handle, $src, $deps = [], $version = false, $inFooter = false): bool
{
    $GLOBALS['fchub_cp_test_scripts'][$handle] = ['src' => $src, 'deps' => $deps, 'version' => $version, 'in_footer' => $inFooter];
    return true;
}

function wp_enqueue_script($handle, $src = '', $deps = [], $version = false, $inFooter = false): void
{
    $GLOBALS['fchub_cp_test_enqueued_scripts'][$handle] = true;
    $GLOBALS['fchub_cp_test_asset_events'][] = 'enqueue:' . $handle;
}

function wp_add_inline_script($handle, $data, $position = 'after'): bool
{
    $GLOBALS['fchub_cp_test_inline_scripts'][$handle][$position][] = $data;
    $GLOBALS['fchub_cp_test_asset_events'][] = 'inline:' . $handle . ':' . $position;
    return true;
}

function wp_json_encode($value, $flags = 0, $depth = 512): string|false
{
    return json_encode($value, $flags, $depth);
}

function do_action($hook, ...$args): void
{
    $callbacks = $GLOBALS['fchub_cp_test_actions'][$hook] ?? [];
    usort($callbacks, static fn ($a, $b) => $a['priority'] <=> $b['priority']);
    foreach ($callbacks as $action) {
        ($action['callback'])(...array_slice($args, 0, $action['accepted_args']));
    }
}

function register_block_type($nameOrPath, $args = []): object
{
    $GLOBALS['fchub_cp_test_blocks'][$nameOrPath] = $args;
    return (object) ['name' => $nameOrPath];
}

function current_user_can($capability, ...$args): bool
{
    return $GLOBALS['fchub_cp_test_capabilities'][$capability] ?? false;
}

function wp_get_global_styles($path = [], $context = []): mixed
{
    $styles = $GLOBALS['fchub_cp_test_global_styles'] ?? [];
    $value = $styles;
    foreach ($path as $key) {
        if (!is_array($value) || !array_key_exists($key, $value)) {
            return $styles;
        }
        $value = $value[$key];
    }
    return $value;
}

function get_block_wrapper_attributes($extra = []): string
{
    $GLOBALS['fchub_cp_test_wrapper_attributes'] = $extra;
    $extra['class'] = trim('wp-block-fchub-customer-portal-dashboard ' . ($extra['class'] ?? ''));
    $parts = [];
    foreach ($extra as $name => $value) {
        $parts[] = esc_attr($name) . '="' . esc_attr($value) . '"';
    }
    return implode(' ', $parts);
}

class WP_Block
{
    public array $attributes;
    public array $context;
    public ?string $name;
    public array $inner_blocks = [];
    public array $inner_content = [];
    protected array $available_context;

    public function __construct(public array $parsed_block = [], array $available_context = [])
    {
        $this->attributes = $parsed_block['attrs'] ?? [];
        $this->name = $parsed_block['blockName'] ?? null;
        $this->context = $available_context;
        $this->available_context = $available_context;
        $this->inner_content = $parsed_block['innerContent'] ?? [];
        $this->refresh_context_dependents();
    }

    public function refresh_context_dependents(): void
    {
        $this->available_context = array_merge($this->available_context, $this->context);
        $this->inner_blocks = [];
        foreach ($this->parsed_block['innerBlocks'] ?? [] as $child) {
            $this->inner_blocks[] = new self($child, $this->available_context);
        }
    }

    public function render($options = []): string
    {
        $settings = $GLOBALS['fchub_cp_test_blocks'][$this->name ?? ''] ?? [];
        $html = '';
        $index = 0;
        if (empty($settings['skip_inner_blocks'])) {
            foreach ($this->inner_content as $chunk) {
                $html .= is_string($chunk) ? $chunk : $this->inner_blocks[$index++]->render();
            }
        }
        return isset($settings['render_callback']) ? $settings['render_callback']($this->attributes, $html, $this) : $html;
    }
}


function wp_register_script_module($id, $src, $deps = [], $version = false): void
{
    $GLOBALS['fchub_cp_test_script_modules'][$id] = ['src' => $src, 'deps' => $deps, 'version' => $version];
}

function wp_enqueue_script_module($id): void
{
    $GLOBALS['fchub_cp_test_enqueued_modules'][$id] = true;
}

function wp_interactivity_config($namespace, $config = []): array
{
    $current = $GLOBALS['fchub_cp_test_interactivity_config'][$namespace] ?? [];
    return $GLOBALS['fchub_cp_test_interactivity_config'][$namespace] = array_replace_recursive($current, $config);
}

function wp_interactivity_state($namespace, $state = []): array
{
    $current = $GLOBALS['fchub_cp_test_interactivity_state'][$namespace] ?? [];
    return $GLOBALS['fchub_cp_test_interactivity_state'][$namespace] = array_replace_recursive($current, $state);
}

function wp_interactivity_data_wp_context(array $context, string $namespace = ''): string
{
    $json = empty($context) ? '{}' : json_encode($context, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    return "data-wp-context='" . ($namespace !== '' ? $namespace . '::' : '') . $json . "'";
}

function wp_create_nonce($action = -1): string
{
    return $GLOBALS['fchub_cp_test_nonce'] ?? 'synthetic-rest-nonce';
}

function rest_url($path = '', $scheme = 'rest'): string
{
    return rtrim($GLOBALS['fchub_cp_test_rest_root'] ?? home_url('wp-json/'), '/') . '/' . ltrim($path, '/');
}

function get_current_screen(): ?object
{
    return $GLOBALS['fchub_cp_test_screen'] ?? null;
}

function get_transient(string $transient): mixed
{
    return $GLOBALS['fchub_cp_test_transients'][$transient] ?? false;
}

function set_transient(string $transient, mixed $value, int $expiration = 0): bool
{
    $GLOBALS['fchub_cp_test_transients'][$transient] = $value;
    return true;
}
