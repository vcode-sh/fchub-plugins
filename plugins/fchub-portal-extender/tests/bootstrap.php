<?php

/**
 * Just enough WordPress for the units under test.
 *
 * The plugin runs inside WordPress and has no framework of its own, so the
 * handful of core functions it touches are stubbed here. Anything that would
 * need a database or a real request belongs in the playground, not in here.
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

$GLOBALS['fchub_pe_filters'] = [];
$GLOBALS['fchub_pe_enqueued_styles'] = [];
$GLOBALS['fchub_pe_options'] = [];
$GLOBALS['fchub_pe_option_updates'] = [];

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_url_raw')) {
    function esc_url_raw(string $url, ?array $protocols = null): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        $url = preg_replace('|[^a-z0-9-~+_.?#=!&;,/:%@$\|*\'()\[\]\\x80-\\xff]|i', '', $url) ?? '';
        $allowed = $protocols ?? ['http', 'https'];
        $scheme = parse_url($url, PHP_URL_SCHEME);
        if ($scheme === false || ($scheme !== null && !in_array(strtolower($scheme), $allowed, true))) {
            return '';
        }

        return $url;
    }
}

if (!function_exists('sanitize_key')) {
    function sanitize_key($key): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9_\-]/', '', (string) $key) ?? '');
    }
}

if (!function_exists('sanitize_html_class')) {
    function sanitize_html_class(string $classname, string $fallback = ''): string
    {
        $sanitized = preg_replace('|%[a-fA-F0-9][a-fA-F0-9]|', '', $classname) ?? '';
        $sanitized = preg_replace('/[^A-Za-z0-9_-]/', '', $sanitized) ?? '';

        return $sanitized === '' && $fallback !== '' ? sanitize_html_class($fallback) : $sanitized;
    }
}

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

if (!function_exists('sanitize_title')) {
    function sanitize_title(string $title): string
    {
        $slug = strtolower(trim($title));
        $slug = preg_replace('/[^a-z0-9\-]+/', '-', $slug) ?? '';

        return trim($slug, '-');
    }
}

if (!function_exists('absint')) {
    function absint($maybeint): int
    {
        return abs((int) $maybeint);
    }
}

if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );
    }
}

if (!function_exists('current_time')) {
    function current_time(string $type): string
    {
        return '2026-01-01 00:00:00';
    }
}

if (!function_exists('get_option')) {
    function get_option(string $option, $default = false)
    {
        return $GLOBALS['fchub_pe_options'][$option] ?? $default;
    }
}

if (!function_exists('update_option')) {
    function update_option(string $option, $value, $autoload = null): bool
    {
        $GLOBALS['fchub_pe_options'][$option] = $value;
        $GLOBALS['fchub_pe_option_updates'][] = [
            'option'   => $option,
            'value'    => $value,
            'autoload' => $autoload,
        ];

        return true;
    }
}

if (!function_exists('wp_kses')) {
    /**
     * Minimal allowlist-enforcing wp_kses stub matching WordPress's lowercase
     * tag/attribute filtering for SVG unit tests.
     *
     * @param array<string, array<string, bool>> $allowedHtml
     */
    function wp_kses(string $content, array $allowedHtml): string
    {
        $normalized = [];
        foreach ($allowedHtml as $tag => $attrs) {
            $normalized[strtolower($tag)] = array_change_key_case($attrs, CASE_LOWER);
        }

        $allowedTagList = implode('', array_map(static fn (string $tag): string => '<' . $tag . '>', array_keys($normalized)));
        $stripped = strip_tags($content, $allowedTagList);

        return (string) preg_replace_callback(
            '/<(\/?)([a-z][a-z0-9:-]*)([^>]*?)(\/?)>/i',
            static function (array $match) use ($normalized): string {
                $closing = $match[1] === '/';
                $tag = strtolower($match[2]);
                $selfClosing = $match[4] === '/';

                if (!isset($normalized[$tag])) {
                    return '';
                }

                if ($closing) {
                    return '</' . $tag . '>';
                }

                $allowedAttrs = $normalized[$tag];
                $attrs = '';
                preg_match_all(
                    '/([a-z_:][-a-z0-9_:.]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i',
                    $match[3],
                    $attrMatches,
                    PREG_SET_ORDER
                );
                foreach ($attrMatches as $attr) {
                    $name = strtolower($attr[1]);
                    if (empty($allowedAttrs[$name])) {
                        continue;
                    }
                    $val = $attr[2] !== '' ? $attr[2] : ($attr[3] !== '' ? $attr[3] : ($attr[4] ?? ''));
                    $attrs .= ' ' . $attr[1] . '="' . esc_attr($val) . '"';
                }

                return '<' . $tag . $attrs . ($selfClosing ? ' /' : '') . '>';
            },
            $stripped
        );
    }
}

if (!function_exists('wp_kses_post')) {
    function wp_kses_post(string $data): string
    {
        return strip_tags($data, '<p><a><strong><em><br><ul><ol><li><div><span>');
    }
}

if (!function_exists('add_filter')) {
    function add_filter(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        $GLOBALS['fchub_pe_filters'][$tag][$priority][] = $callback;
        ksort($GLOBALS['fchub_pe_filters'][$tag]);

        return true;
    }
}

if (!function_exists('apply_filters')) {
    function apply_filters(string $tag, $value, ...$args)
    {
        foreach ($GLOBALS['fchub_pe_filters'][$tag] ?? [] as $callbacks) {
            foreach ($callbacks as $callback) {
                $value = $callback($value, ...$args);
            }
        }

        return $value;
    }
}

if (!function_exists('add_action')) {
    function add_action(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        return add_filter($tag, $callback, $priority, $acceptedArgs);
    }
}

if (!function_exists('is_admin')) {
    function is_admin(): bool
    {
        return $GLOBALS['fchub_pe_is_admin'] ?? false;
    }
}

if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style(string $handle): void
    {
        $GLOBALS['fchub_pe_enqueued_styles'][] = $handle;
    }
}

/**
 * FluentCart's own icon whitelist, copied verbatim from
 * CustomerProfileHandler::renderCustomerMenu() in FluentCart 1.6.0.
 *
 * Tests merge our filter on top of this, so if FluentCart ever widens or
 * narrows it upstream, the merge behaviour here still describes what we do.
 */
function fchub_pe_fluentcart_allowed_svg_tags(): array
{
    return [
        'svg' => [
            'xmlns' => true,
            'width' => true,
            'height' => true,
            'viewBox' => true,
            'fill' => true,
            'stroke' => true,
            'stroke-width' => true,
            'class' => true,
        ],
        'path' => [
            'd' => true,
            'fill' => true,
            'stroke' => true,
            'stroke-width' => true,
        ],
        'g' => [
            'fill' => true,
            'stroke' => true,
        ],
    ];
}

spl_autoload_register(function (string $class): void {
    foreach ([
        'FChubPortalExtender\\Tests\\' => __DIR__ . '/',
        'FChubPortalExtender\\' => dirname(__DIR__) . '/app/',
    ] as $prefix => $baseDir) {
        if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
            continue;
        }

        $relative = substr($class, strlen($prefix));
        $file = $baseDir . str_replace('\\', '/', $relative) . '.php';

        if (file_exists($file)) {
            require_once $file;
        }

        return;
    }
});
