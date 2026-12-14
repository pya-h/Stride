<?php

declare(strict_types=1);

use Bench\Stride\AppModule;
use Stride\Application;

$root = dirname(__DIR__);

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 3) . '/src/autoload.php';

Application::create(AppModule::class, root: $root)->run();
