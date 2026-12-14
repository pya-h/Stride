<?php

declare(strict_types=1);

namespace Bench\Stride;

use Bench\Stride\Http\GlobalOneMiddleware;
use Bench\Stride\Http\GlobalThreeMiddleware;
use Bench\Stride\Http\GlobalTwoMiddleware;
use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;

#[Module(
    providers: [PdoDatabase::class, UserStore::class],
    bindings: [Database::class => PdoDatabase::class],
    controllers: [BenchController::class, DbController::class],
)]
final class AppModule
{
}
