<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    if (!in_array(PHP_SAPI, ['cli', 'phpdbg'], true)) {
        exit;
    }

    define('ABSPATH', __DIR__);
}

require_once __DIR__ . '/stubs/wp-stubs.php';

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'FChubRedsys\\' => dirname(__DIR__) . '/app/',
        'FChubRedsys\\Tests\\' => __DIR__ . '/',
    ];

    foreach ($prefixes as $prefix => $basePath) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $relativeClass = substr($class, strlen($prefix));
        $file = $basePath . str_replace('\\', '/', $relativeClass) . '.php';

        if (is_file($file)) {
            require_once $file;
        }

        return;
    }
});
