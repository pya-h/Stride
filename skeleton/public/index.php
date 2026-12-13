<?php

declare(strict_types=1);

use App\AppModule;
use Stride\Application;

$root = dirname(__DIR__);

$autoload = getenv('STRIDE_AUTOLOAD');
if (is_string($autoload) && $autoload !== '' && is_file($autoload)) {
    require $autoload;
} elseif (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    require dirname($root) . '/src/autoload.php';
}

Application::create(AppModule::class, root: $root)->run();
