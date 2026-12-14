<?php

declare(strict_types=1);

use Bench\Stride\AppModule;
use Bench\Stride\Http\GlobalOneMiddleware;
use Bench\Stride\Http\GlobalThreeMiddleware;
use Bench\Stride\Http\GlobalTwoMiddleware;

return [
    'name' => 'Stride bench app',
    'namespace' => 'Bench\\Stride\\',
    'paths' => ['app'],
    'app_module' => AppModule::class,
    'debug' => false,
    'middleware' => [
        GlobalOneMiddleware::class,
        GlobalTwoMiddleware::class,
        GlobalThreeMiddleware::class,
    ],
    'database' => [
        'default' => 'app',
        'connections' => [
            'app' => [
                'dsn' => 'sqlite:' . dirname(__DIR__) . '/var/bench.sqlite',
            ],
        ],
    ],
];
