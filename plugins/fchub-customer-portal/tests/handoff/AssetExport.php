<?php

declare(strict_types=1);

namespace FChubCustomerPortal\Tests\Handoff;

use RuntimeException;

defined('ABSPATH') || exit;

/** Exports an exact local asset set, including the installed native manifest closure. */
final class HandoffAssets
{
    public array $assets = [];
    public array $hashes = [];
    public array $missingCssAssets = [];

    public function add(string $url): void
    {
        $path = (string) parse_url(html_entity_decode($url), PHP_URL_PATH);
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }
        $path = '/' . implode('/', $segments);
        if (isset($this->assets[$path])) {
            return;
        }
        $contentPath = (string) parse_url(content_url('/'), PHP_URL_PATH);
        $file = str_starts_with($path, $contentPath)
            ? WP_CONTENT_DIR . '/' . substr($path, strlen($contentPath))
            : ABSPATH . ltrim($path, '/');
        if (!is_file($file)) {
            throw new RuntimeException('Missing exported asset: ' . $path);
        }
        $mime = match (strtolower(pathinfo($file, PATHINFO_EXTENSION))) {
            'js', 'mjs' => 'text/javascript', 'css' => 'text/css', 'woff' => 'font/woff',
            'woff2' => 'font/woff2', 'ttf' => 'font/ttf', 'eot' => 'application/vnd.ms-fontobject', 'svg' => 'image/svg+xml', 'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
            default => throw new RuntimeException('Unsupported exported asset type: ' . $path),
        };
        $bytes = file_get_contents($file);
        $this->assets[$path] = ['base64' => base64_encode($bytes), 'contentType' => $mime];
        $this->hashes[$path] = hash('sha256', $bytes);
        if ($mime === 'text/css') {
            preg_match_all('/url\(\s*[\'\"]?([^\s)\'\"]+)/', $bytes, $matches);
            foreach ($matches[1] as $relative) {
                if (!str_starts_with($relative, 'data:')) {
                    try {
                        $this->add(dirname($path) . '/' . $relative);
                    } catch (RuntimeException $error) {
                        if (!str_starts_with($error->getMessage(), 'Missing exported asset:')) {
                            throw $error;
                        }
                        $this->missingCssAssets[] = $error->getMessage();
                    }
                }
            }
        }
    }

    public function printed(string $html): void
    {
        if (preg_match('/<script[^>]*type="importmap"[^>]*>(.*?)<\/script>/s', $html, $map)) {
            $imports = json_decode($map[1], true, 512, JSON_THROW_ON_ERROR);
            foreach ($imports['imports'] as $url) {
                $this->add($url);
            }
        }
        preg_match_all('/<(?:script|link)\b[^>]*(?:src|href)=[\'\"]([^\'\"]+)/', $html, $matches);
        foreach ($matches[1] as $url) {
            if (str_contains($url, '://') && parse_url($url, PHP_URL_HOST) !== parse_url(home_url(), PHP_URL_HOST)) {
                throw new RuntimeException('Remote printed asset is outside acceptance: ' . $url);
            }
            $this->add($url);
        }
    }

    public function native(): array
    {
        $root = WP_PLUGIN_DIR . '/fluent-cart/assets/';
        $manifest = json_decode(file_get_contents($root . 'manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        $entry = 'resources/public/customer-profile/Start.js';
        $seen = $files = [];
        $visit = function (string $key) use (&$visit, &$seen, &$files, $manifest): void {
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $item = $manifest[$key] ?? throw new RuntimeException('Missing native manifest record: ' . $key);
            foreach (array_merge([$item['file']], $item['css'] ?? [], $item['assets'] ?? []) as $file) {
                $files[$file] = true;
                $this->add(plugins_url('fluent-cart/assets/' . $file));
            }
            foreach (array_merge($item['imports'] ?? [], $item['dynamicImports'] ?? []) as $import) {
                $visit($import);
            }
        };
        $visit($entry);
        return ['entry' => $manifest[$entry]['file'], 'manifestRecords' => count($seen), 'manifestFiles' => count($files)];
    }
}
