<?php

declare(strict_types=1);

return [
    'name' => 'Stride Fiber example',
    'namespace' => 'Example\\Fiber\\',
    'paths' => ['app'],
    'app_module' => Example\Fiber\AppModule::class,
    'server' => [
        'runtime' => 'fiber',
        'task_workers' => 0,
        'max_requests' => 0,
        'max_rss_bytes' => 0,
    ],
];
