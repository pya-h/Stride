<?php

declare(strict_types=1);

namespace Example\Lifecycle;

use Stride\Attributes\Module;

#[Module(
    controllers: [LifecycleController::class],
)]
final class AppModule
{
}
