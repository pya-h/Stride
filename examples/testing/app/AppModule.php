<?php

declare(strict_types=1);

namespace Example\Testing;

use Stride\Attributes\Module;

#[Module(
    controllers: [QuoteController::class],
    providers: [QuoteService::class],
)]
final class AppModule
{
}
