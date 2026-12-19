<?php

declare(strict_types=1);

namespace Example\Env;

use Stride\Attributes\Module;

#[Module(controllers: [EnvController::class])]
final class AppModule
{
}
