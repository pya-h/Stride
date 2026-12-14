<?php

declare(strict_types=1);

namespace Example\Log;

use Stride\Log\Logger;

final class LoggerService
{
    public function __construct(private readonly Logger $logger)
    {
    }

    public function log(string $message): void
    {
        $this->logger->info($message);
    }
}
