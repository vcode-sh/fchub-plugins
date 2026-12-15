<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Theme;

defined('ABSPATH') || exit;

/** Resolves visual roles without acquiring or changing WordPress styles. */
final readonly class ThemeTokens
{
    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $globalStyles
     * @return array<string, string>
     */
    public static function resolve(array $attributes, array $globalStyles): array
    {
        $local = self::at($attributes, ['style']);
        $block = self::at($globalStyles, ['blocks', 'fchub-customer-portal/dashboard']);
        $trees = [is_array($local) ? $local : [], is_array($block) ? $block : [], $globalStyles];
        $text = self::preset($attributes['textColor'] ?? null);
        $surface = self::preset($attributes['backgroundColor'] ?? null);
        return [
            '--fcp-text' => $text ?? self::first($trees, ['color', 'text']) ?? 'CanvasText',
            '--fcp-surface' => $surface ?? self::first($trees, ['color', 'background']) ?? 'Canvas',
            '--fcp-accent' => self::first($trees, ['elements', 'button', 'color', 'background']) ?? 'CanvasText',
            '--fcp-on-accent' => self::first($trees, ['elements', 'button', 'color', 'text']) ?? 'Canvas',
            '--fcp-radius' => self::shape(self::at($trees[0], ['border', 'radius']), ['topLeft', 'topRight', 'bottomRight', 'bottomLeft'])
                ?? self::first(
                    array_slice($trees, 1),
                    ['elements', 'button', 'border', 'radius'],
                    ['topLeft', 'topRight', 'bottomRight', 'bottomLeft'],
                ) ?? '0.5rem',
            '--fcp-gap' => self::first(array_slice($trees, 0, 2), ['spacing', 'blockGap'], ['top', 'left'])
                ?? 'var(--wp--style--block-gap, 1.5rem)',
        ];
    }

    /** @param array<string, string> $tokens */
    public static function inlineStyle(array $tokens): string
    {
        $css = '';
        foreach ($tokens as $name => $value) {
            $css .= $name . ':' . $value . ';';
        }
        return $css;
    }

    /**
     * @param array<string, mixed> $styles
     * @param list<string> $path
     */
    private static function at(array $styles, array $path): mixed
    {
        $value = $styles;
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return $value;
    }

    /**
     * @param list<array<string, mixed>> $trees
     * @param list<string> $path
     * @param list<string> $keys
     */
    private static function first(array $trees, array $path, array $keys = []): ?string
    {
        foreach ($trees as $tree) {
            $value = self::shape(self::at($tree, $path), $keys);
            if ($value !== null) {
                return $value;
            }
        }
        return null;
    }

    /**
     * Structured native spacing uses top/left; radius uses clockwise corners. Missing sides resolve to zero.
     * @param list<string> $keys
     */
    private static function shape(mixed $value, array $keys): ?string
    {
        if (!is_array($value)) {
            return self::scalar($value);
        }
        if ($keys === [] || array_diff(array_keys($value), $keys) !== [] || $value === []) {
            return null;
        }
        $parts = [];
        foreach ($keys as $key) {
            $part = array_key_exists($key, $value) ? self::scalar($value[$key]) : '0';
            if ($part === null) {
                return null;
            }
            $parts[] = $part;
        }
        return implode(' ', $parts);
    }

    private static function scalar(mixed $value): ?string
    {
        if ((!is_string($value) && !is_numeric($value)) || trim((string) $value) === '') {
            return null;
        }
        return preg_replace('/var:preset\|([a-zA-Z0-9-]+)\|([a-zA-Z0-9-]+)/', 'var(--wp--preset--$1--$2)', trim((string) $value));
    }

    private static function preset(mixed $slug): ?string
    {
        return is_string($slug) && preg_match('/\A[a-zA-Z0-9-]+\z/', $slug) === 1 ? 'var(--wp--preset--color--' . $slug . ')' : null;
    }
}
