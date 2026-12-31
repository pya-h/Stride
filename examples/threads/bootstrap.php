<?php

declare(strict_types=1);

$root = __DIR__;
$vendorAutoload = $root . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;

    return;
}

$repoAutoload = dirname($root, 2) . '/src/autoload.php';
if (is_file($repoAutoload)) {
    require_once $repoAutoload;
}

spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'Example\\Threads\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = $root . '/app/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
