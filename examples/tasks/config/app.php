<?php

declare(strict_types=1);

return [
    'name' => 'Stride tasks example',
    'namespace' => 'Example\\Tasks\\',
    'paths' => ['app'],
    'app_module' => Example\Tasks\AppModule::class,
    'http' => [
        'max_body_bytes' => 65_536,
    ],
    'api' => [
        'token' => 'dev-token',
    ],
];
