<?php

declare(strict_types=1);

// Worker mode (experimental): boots the app once per worker process and
// serves from the native loop. Needs the stride extension loaded, e.g.
// php -d extension=stride.so server.php  (see ext/README.md).

use App\AppModule;
use Stride\Application;

$root = __DIR__;

$autoload = getenv('STRIDE_AUTOLOAD');
if (is_string($autoload) && $autoload !== '' && is_file($autoload)) {
    require $autoload;
} elseif (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    require dirname($root) . '/src/autoload.php';
}

Application::create(AppModule::class, root: $root)->serve(
    host: getenv('STRIDE_HOST') ?: '0.0.0.0',
    port: (int) (getenv('STRIDE_PORT') ?: 8080),
    workers: (int) (getenv('STRIDE_WORKERS') ?: 1),
    runtime: 'native',
);
