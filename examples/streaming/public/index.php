<?php

declare(strict_types=1);

use Example\Streaming\AppModule;
use Stride\Application;

$root = dirname(__DIR__);

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 2) . '/src/autoload.php';

Application::create(AppModule::class, root: $root)->run();
