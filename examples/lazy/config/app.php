<?php

declare(strict_types=1);

return [
    'name' => 'Stride lazy example',
    'namespace' => 'Example\\Lazy\\',
    'paths' => ['app'],
    'app_module' => Example\Lazy\AppModule::class,
    'providers' => [
        // defer handler-only providers until first use
        'auto_lazy' => true,
        // eager consumers of a lazy provider can hold an interface proxy;
        // every consumer here is lazy itself, so the proxy is not needed
        // 'lazy_proxy' => true,
    ],
];
