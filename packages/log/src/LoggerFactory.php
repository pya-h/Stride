<?php

declare(strict_types=1);

namespace Stride\Log;

use Stride\Config\Config;

final class LoggerFactory
{
    public static function create(Config $config): Logger
    {
        $driver = (string) ($config->get('log.driver') ?? 'error_log');

        switch ($driver) {
            case 'error_log':
                return new ErrorLogLogger();
            case 'stream':
                $target = $config->string('log.stream');

                return StreamLogger::open($target);
            case 'json':
                $target = $config->string('log.stream');

                return JsonLogger::open($target);
            default:
                throw new \InvalidArgumentException("Unknown logger driver: {$driver}");
        }
    }
}
