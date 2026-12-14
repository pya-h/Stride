<?php

declare(strict_types=1);

namespace Example\Log;

use Example\Log\LoggerService;
use Example\Log\LogController;
use Stride\Attributes\Module;
use Stride\Log\ErrorLogLogger;
use Stride\Log\Logger;

#[Module(
    providers: [ErrorLogLogger::class, LoggerService::class],
    bindings: [Logger::class => ErrorLogLogger::class],
    controllers: [LogController::class]
)]
final class AppModule
{
}
