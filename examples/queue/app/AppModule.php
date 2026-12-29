<?php

declare(strict_types=1);

namespace Example\Queue;

use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;
use Stride\Queue\QueueDriver;
use Stride\Queue\Drivers\DatabaseQueueDriver;

#[Module(
    providers: [QueueDispatcher::class, PdoDatabase::class, DatabaseQueueDriver::class, ConsoleMailer::class],
    controllers: [QueueController::class],
    bindings: [
        Database::class => PdoDatabase::class,
        QueueDriver::class => DatabaseQueueDriver::class,
        Mailer::class => ConsoleMailer::class,
    ],
)]
final class AppModule {}
