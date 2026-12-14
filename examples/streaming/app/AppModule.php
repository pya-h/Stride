<?php

declare(strict_types=1);

namespace Example\Streaming;

use Stride\Attributes\Module;

#[Module(controllers: [StreamController::class])]
final class AppModule
{
}
