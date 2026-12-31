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

$ownerPid = getmypid();
register_shutdown_function(static function () use ($ownerPid): void {
    // forked worker processes inherit shutdown callbacks; only the owning runner removes temp trees
    if (getmypid() !== $ownerPid) {
        return;
    }
    foreach (Harness::$temporaryDirectories as $directory) {
        \Stride\Tests\removeTree($directory);
    }
});
