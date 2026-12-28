<?php

declare(strict_types=1);

namespace Example\Orm;

use Example\Orm\Users\UserController;
use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;

#[Module(
    bindings: [Database::class => PdoDatabase::class],
    controllers: [UserController::class],
)]
final class AppModule {}
