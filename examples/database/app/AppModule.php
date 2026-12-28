<?php

declare(strict_types=1);

namespace Example\Database;

use Example\Database\Notes\NotesController;
use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;

#[Module(
    bindings: [Database::class => PdoDatabase::class],
    controllers: [NotesController::class],
)]
final class AppModule
{
}
