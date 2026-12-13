<?php

declare(strict_types=1);

use App\Http\JsonErrors;
use App\Http\Middleware\RequestId;
use function Stride\env;

return [
    'name' => 'Stride skeleton',
    'namespace' => 'App\\',
    'paths' => ['app'],
    'app_module' => App\AppModule::class,
    'prefix' => '',
    'middleware' => [
        RequestId::class,
    ],
    'exception_handler' => JsonErrors::class,
    'debug' => env('APP_DEBUG', true),
    'http' => [
        'max_body_bytes' => 1_048_576,
    ],
    'api' => [
        'key' => env('API_KEY', 'dev-key'),
    ],
];
