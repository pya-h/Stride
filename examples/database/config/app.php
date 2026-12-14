<?php

declare(strict_types=1);

return [
    'name' => 'Stride database example',
    'namespace' => 'Example\\Database\\',
    'paths' => ['app'],
    'app_module' => Example\Database\AppModule::class,
    'database' => [
        'default' => 'app',
        'connections' => [
            'app' => [
                // in-memory SQLite for a zero-setup example; use a file DSN for persistence
                'dsn' => 'sqlite::memory:',
            ],
        ],
    ],
];
