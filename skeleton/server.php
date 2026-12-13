<?php

declare(strict_types=1);

// Worker mode is experimental and lands with the native core (M3).
// This entry point exists so the intended shape is visible today.

use App\AppModule;
use Stride\Application;

$root = dirname(__DIR__);
$vendor = $root . '/vendor/autoload.php';

if (is_file($vendor)) {
    require $vendor;
} else {
    require dirname($root) . '/src/autoload.php';
}

Application::create(AppModule::class, root: $root)->serve(
    host: getenv('STRIDE_HOST') ?: '0.0.0.0',
    port: (int) (getenv('STRIDE_PORT') ?: 8080),
    workers: (int) (getenv('STRIDE_WORKERS') ?: 1),
);
