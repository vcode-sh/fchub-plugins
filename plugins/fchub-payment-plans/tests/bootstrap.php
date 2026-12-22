<?php

declare(strict_types=1);

require_once __DIR__ . '/stubs/wp-stubs.php';

spl_autoload_register(static function (string $class): void {
    $prefixes = [
        'FChubPaymentPlans\\Tests\\' => __DIR__ . '/',
        'FChubPaymentPlans\\' => dirname(__DIR__) . '/app/',
    ];

    foreach ($prefixes as $prefix => $basePath) {
        if (! str_starts_with($class, $prefix)) {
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
