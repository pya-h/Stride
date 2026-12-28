<?php

declare(strict_types=1);

return [
    'name' => 'Stride contract-first example',
    'namespace' => 'Example\\ContractFirst\\',
    'paths' => ['app'],
    'app_module' => Example\ContractFirst\AppModule::class,
    'cli' => [
        'providers' => [Stride\ContractFirst\ContractFirstCommandProvider::class],
    ],
];
