<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Stride\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
        return;
    }

    // Monorepo dev: optional packages (packages/<name>/src). No-op unless referenced.
    $parts = explode('\\', $relative);
    if (count($parts) < 2) {
        return;
    }
    $package = strtolower((string) array_shift($parts));
    $packageDir = null;
    $packagesRoot = dirname(__DIR__) . '/packages';
    if (is_dir($packagesRoot)) {
        $entries = @scandir($packagesRoot);
        if ($entries !== false) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (str_replace('-', '', strtolower($entry)) === str_replace('-', '', $package)) {
                    $packageDir = $packagesRoot . '/' . $entry;

                    break;
                }
            }
        }
    }
    if ($packageDir !== null) {
        $packageFile = $packageDir . '/src/' . implode('/', $parts) . '.php';
        if (is_file($packageFile)) {
            require $packageFile;
        }
    }
});

require_once __DIR__ . '/functions.php';
