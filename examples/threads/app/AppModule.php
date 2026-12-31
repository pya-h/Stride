<?php

declare(strict_types=1);

namespace Example\Threads;

use Stride\Async\ThreadPool;
use Stride\Attributes\Module;

#[Module(
    bindings: [ThreadPool::class => ConfiguredThreadPool::class],
    controllers: [ThreadsController::class],
)]
final class AppModule {}
