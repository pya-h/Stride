<?php

declare(strict_types=1);

return [
    'name' => 'Stride HTTP client example',
    'namespace' => 'Example\\HttpClient\\',
    'paths' => ['app'],
    'app_module' => Example\HttpClient\AppModule::class,
    'cli' => [
        'providers' => [Stride\HttpClient\HttpClientCommandProvider::class],
    ],
];
