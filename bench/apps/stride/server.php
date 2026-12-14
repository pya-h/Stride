<?php

declare(strict_types=1);

// Worker mode entrypoint for the bench app (experimental native loop).
//   STRIDE_HOST=127.0.0.1 STRIDE_PORT=18080 STRIDE_WORKERS=2 \
//     php -d extension=ext/target/release/libstride_ext.so bench/apps/stride/server.php

use Bench\Stride\AppModule;
use Stride\Application;

$root = __DIR__;

require is_file($root . '/vendor/autoload.php')
    ? $root . '/vendor/autoload.php'
    : dirname($root, 3) . '/src/autoload.php';

Application::create(AppModule::class, root: $root)->serve(
    host: getenv('STRIDE_HOST') ?: '127.0.0.1',
    port: (int) (getenv('STRIDE_PORT') ?: 18080),
    workers: (int) (getenv('STRIDE_WORKERS') ?: 1),
);
