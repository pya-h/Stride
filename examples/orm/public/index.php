<?php

declare(strict_types=1);

use Example\Orm\AppModule;
use Stride\Application;

$root = dirname(__DIR__);

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 2) . '/src/autoload.php';

// Monorepo dev fallback (no composer install): load optional packages.
foreach (['db' => 'Db', 'orm' => 'Orm'] as $package => $segment) {
    $prefix = 'Stride\\' . $segment . '\\';
    if (!class_exists($prefix . 'Database', false) && !class_exists($prefix . 'Orm', false)) {
        $src = dirname($root, 2) . '/packages/' . $package . '/src';
        if (is_dir($src)) {
            spl_autoload_register(static function (string $class) use ($prefix, $src): void {
                if (!str_starts_with($class, $prefix)) {
                    return;
                }
                $file = $src . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            });
        }
    }
}

Application::create(AppModule::class, root: $root)->run();
