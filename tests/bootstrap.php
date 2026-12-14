<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';
$vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require $vendorAutoload;
}
require __DIR__ . '/Harness.php';
require __DIR__ . '/Support.php';

use Stride\Tests\Harness;

register_shutdown_function(static function (): void {
    foreach (Harness::$temporaryDirectories as $directory) {
        \Stride\Tests\removeTree($directory);
    }
});
