<?php

declare(strict_types=1);

namespace Example\Lifecycle;

use Example\Lifecycle\Http\RequestContext;
use Stride\Attributes\Module;

#[Module(
    providers: [RequestContext::class],
    controllers: [LifecycleController::class],
)]
final class AppModule
{
}
