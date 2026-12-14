<?php

declare(strict_types=1);

namespace Stride\Log;

use Psr\Log\LoggerTrait;

final class ErrorLogLogger implements Logger
{
    use LoggerTrait;

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        error_log((string) $message, 0);
    }
}
