<?php

declare(strict_types=1);

namespace Example\Async;

use Stride\Attributes\Module;
use Stride\Db\Database;

#[Module(
    bindings: [Database::class => OptionBDatabase::class],
    controllers: [AsyncController::class],
)]
final class AppModule {}
