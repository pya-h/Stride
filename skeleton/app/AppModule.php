<?php

declare(strict_types=1);

namespace App;

use App\Users\UsersModule;
use Stride\Attributes\Module;

#[Module(
    imports: [UsersModule::class],
    controllers: [HealthController::class],
)]
final class AppModule
{
}
