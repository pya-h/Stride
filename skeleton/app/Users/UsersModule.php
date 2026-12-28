<?php

declare(strict_types=1);

namespace App\Users;

use Stride\Attributes\Module;

#[Module(
    controllers: [UserController::class],
    bindings: [UserRepository::class => InMemoryUserRepository::class],
)]
final class UsersModule
{
}
