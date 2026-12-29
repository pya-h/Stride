<?php

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$root = dirname(__DIR__);
if (is_string($path)) {
    $staticRoots = ['/frontend/', '/frontend-typescript/'];
    foreach ($staticRoots as $staticRoot) {
        if (!str_starts_with($path, $staticRoot)) {
            continue;
        }
        $file = realpath($root . $path);
        $allowedRoot = realpath($root . rtrim($staticRoot, '/'));
        if ($file !== false && $allowedRoot !== false && str_starts_with($file, $allowedRoot . DIRECTORY_SEPARATOR) && is_file($file)) {
            $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $contentTypes = [
                'css' => 'text/css',
                'html' => 'text/html',
                'js' => 'text/javascript',
                'json' => 'application/json',
            ];
            header('Content-Type: ' . ($contentTypes[$extension] ?? 'application/octet-stream'));
            readfile($file);
            exit;
        }
    }
}

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 2) . '/src/autoload.php';

use Example\HttpClient\AppModule;
use Stride\Application;

Application::create(AppModule::class, root: $root)->run();
