<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';
require __DIR__ . '/Harness.php';
require __DIR__ . '/Support.php';

// Monorepo dev: load optional packages (packages/*/src) when referenced.
// This does not load any package code unless a class is actually used.
spl_autoload_register(static function (string $class): void {
    $prefix = 'Stride\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix)); // e.g. Db\\PdoDatabase or Db\\Migration\\Foo
    $parts = explode('\\', $relative);
    if (count($parts) < 2) {
        return;
    }
    $package = strtolower((string) array_shift($parts)); // first segment = package dir name
    $file = dirname(__DIR__) . '/packages/' . $package . '/src/' . implode('/', $parts) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use Stride\Tests\Harness;

register_shutdown_function(static function (): void {
    foreach (Harness::$temporaryDirectories as $directory) {
        \Stride\Tests\removeTree($directory);
    }
});
