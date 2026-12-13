<?php

declare(strict_types=1);

namespace Example\Hello;

use Stride\Attributes\Module;

#[Module(controllers: [GreetingController::class])]
final class AppModule
{
}
