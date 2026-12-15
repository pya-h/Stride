<?php

declare(strict_types=1);

namespace Example\Orm;

use Example\Orm\Orm\Client;
use Example\Orm\Users\UserController;
use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;

#[Module(
    providers: [PdoDatabase::class, Client::class],
    bindings: [Database::class => PdoDatabase::class],
    controllers: [UserController::class],
)]
final class AppModule {}
