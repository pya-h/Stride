<?php

declare(strict_types=1);

namespace Stride\Db;

use Stride\Config\Config;

/**
 * Option B database factory: returns PdoDatabase on sync runtimes and delegates
 * to stride/async PooledPdoDatabase automatically when an async runtime is active.
 */
final class DatabaseFactory
{
    private function __construct() {}

    public static function create(Config $config, ?string $connection = null): Database
    {
        $poolEnabled = $config->get('database.pool.enabled', true) !== false;
        if (class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync()
            && get_class(\Stride\Async\Async::runtime()) === 'Stride\\AsyncFiber\\FiberRuntime') {
            if (class_exists('Stride\\AsyncFiber\\Db\\DatabaseFactory')) {
                return \Stride\AsyncFiber\Db\DatabaseFactory::create($config, $connection);
            }

            throw new \RuntimeException(
                'Fiber runtime cannot use blocking PDO. Install an async-fiber database adapter or select a non-Fiber runtime.',
            );
        }
        if ($poolEnabled
            && class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync()
            && class_exists('Stride\\Async\\Db\\DatabaseFactory')) {
            return \Stride\Async\Db\DatabaseFactory::create($config, $connection);
        }

        return new PdoDatabase($config, $connection);
    }
}
