<?php

declare(strict_types=1);

return [
    'name' => 'Stride async example',
    'namespace' => 'Example\\Async\\',
    'paths' => ['app'],
    'app_module' => Example\Async\AppModule::class,
    'server' => [
        // auto prefers Swoole/OpenSwoole, then native, then Fiber when installed
        'runtime' => 'auto',
        'task_workers' => 2,
        'max_coroutines' => 10_000,
        'max_requests' => 0,
        'max_rss_bytes' => 0,
    ],
    'database' => [
        'default' => 'app',
        'connections' => [
            'app' => [
                'dsn' => 'sqlite:' . dirname(__DIR__) . '/var/app.sqlite',
            ],
        ],
        'pool' => [
            'enabled' => true,
            'min' => 0,
            'max' => 8,
            'borrow_timeout_ms' => 5_000,
        ],
    ],
];
