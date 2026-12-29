<?php

declare(strict_types=1);

use Example\Queue\AppModule;
use Stride\Queue\Cli\QueueCommandProvider;
use Stride\Queue\Compiler\QueueMetadataGenerator;

return [
    'name' => 'Stride queue example',
    'namespace' => 'Example\\Queue\\',
    'paths' => ['app'],
    'app_module' => AppModule::class,
    'debug' => false,
    'database' => [
        'default' => 'queue',
        'connections' => [
            'queue' => ['dsn' => 'sqlite:' . dirname(__DIR__) . '/var/queue.sqlite'],
        ],
    ],
    'queue' => [
        'metadata' => dirname(__DIR__) . '/var/cache/stride/jobs.php',
    ],
    'generators' => [QueueMetadataGenerator::class],
    'cli' => ['providers' => [QueueCommandProvider::class]],
];
