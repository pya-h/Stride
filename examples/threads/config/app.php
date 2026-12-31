<?php

declare(strict_types=1);

return [
    'name' => 'Stride threads example',
    'namespace' => 'Example\\Threads\\',
    'paths' => ['app'],
    'app_module' => Example\Threads\AppModule::class,
    'threads' => [
        'workers' => 2,
        'autoload' => dirname(__DIR__) . '/bootstrap.php',
    ],
];
