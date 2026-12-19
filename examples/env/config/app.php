<?php

declare(strict_types=1);

use Example\Env\AppModule;
use Example\Env\Env;

require_once __DIR__ . '/env.php';

return [
    'name' => Env::app()->name(),
    'namespace' => 'Example\\Env\\',
    'paths' => ['app'],
    'app_module' => AppModule::class,
    'debug' => Env::app()->debug(),
    'http' => [
        'max_body_bytes' => Env::http()->maxBodyBytes(),
    ],
];
