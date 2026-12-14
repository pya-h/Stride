<?php

declare(strict_types=1);

namespace Example\Cache;

use Example\Cache\Counter;
use Example\Cache\CounterController;
use Stride\Attributes\Module;
use Stride\Cache\ArrayCache;
use Stride\Cache\Cache;

#[Module(
    providers: [ArrayCache::class, Counter::class],
    bindings: [Cache::class => ArrayCache::class],
    controllers: [CounterController::class]
)]
final class AppModule
{
}
