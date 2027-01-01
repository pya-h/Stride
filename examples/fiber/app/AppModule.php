<?php

declare(strict_types=1);

namespace Example\Fiber;

use Stride\Attributes\Module;

#[Module(controllers: [FiberController::class])]
final class AppModule {}
