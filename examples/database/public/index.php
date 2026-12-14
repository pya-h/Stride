<?php

declare(strict_types=1);

use Example\Database\AppModule;
use Stride\Application;

$root = dirname(__DIR__);

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 2) . '/src/autoload.php';

// Monorepo dev fallback (no composer install): load optional DB package.
if (!class_exists(\Stride\Db\Database::class, false)) {
    $dbSrc = dirname($root, 2) . '/packages/db/src';
    if (is_dir($dbSrc)) {
        spl_autoload_register(static function (string $class) use ($dbSrc): void {
            $prefix = 'Stride\\Db\\';
            if (!str_starts_with($class, $prefix)) {
                return;
            }
            $file = $dbSrc . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }
}

Application::create(AppModule::class, root: $root)->run();
