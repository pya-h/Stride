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
                // File-backed SQLite: an :memory: database would be a fresh
                // empty database on every request under PHP-FPM.
                'dsn' => 'sqlite:' . dirname(__DIR__) . '/var/app.sqlite',
            ],
        ],
    ],
];
