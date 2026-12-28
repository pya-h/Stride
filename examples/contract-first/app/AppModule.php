<?php

declare(strict_types=1);

namespace Example\ContractFirst;

use Stride\Attributes\Module;

#[Module(controllers: [ContractController::class])]
final class AppModule
{
}
