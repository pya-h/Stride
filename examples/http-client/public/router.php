<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$file = dirname(__DIR__) . $path;
if (is_string($path) && (
    str_starts_with($path, '/frontend/')
    || str_starts_with($path, '/frontend-typescript/')
) && is_file($file)) {
    return false;
}

$root = dirname(__DIR__);

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 2) . '/src/autoload.php';

use Example\HttpClient\AppModule;
use Stride\Application;

Application::create(AppModule::class, root: $root)->run();
