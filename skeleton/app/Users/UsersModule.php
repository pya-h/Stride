<?php

declare(strict_types=1);

namespace App\Users;

use Stride\Attributes\Module;

#[Module(
    controllers: [UserController::class],
    providers: [
        UserService::class,
        InMemoryUserRepository::class,
        CurrentUser::class,
    ],
    bindings: [UserRepository::class => InMemoryUserRepository::class],
    exports: [UserService::class],
)]
final class UsersModule
{
}
