<?php

declare(strict_types=1);

namespace Stride\Log;

use Psr\Log\LoggerTrait;

final class ErrorLogLogger implements Logger
{
    use LoggerTrait;
    use LogFormatting;

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $level = self::assertValidLevel($level);
        error_log('[' . $level . '] ' . self::escapeNewlines(self::interpolate(self::stringifyMessage($message), $context)), 0);
    }
}
