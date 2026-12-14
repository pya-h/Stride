<?php

declare(strict_types=1);

return [
    'name' => 'Stride lifecycle example',
    'namespace' => 'Example\\Lifecycle\\',
    'paths' => ['app'],
    'app_module' => Example\Lifecycle\AppModule::class,
    // global middleware wraps routing, so it also decorates 404/405 replies
    'middleware' => [
        Stride\Packages\Cors\CorsMiddleware::class,
    ],
];
