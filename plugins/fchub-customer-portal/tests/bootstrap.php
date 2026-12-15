<?php

declare(strict_types=1);

define('ABSPATH', '/tmp/wordpress/');
define('FCHUB_CP_PATH', dirname(__DIR__) . '/');

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/stubs/wordpress.php';
require __DIR__ . '/stubs/fluentcart.php';
require_once __DIR__ . '/stubs/editor.php';
