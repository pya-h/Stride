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
        if ($poolEnabled
            && class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync()
            && class_exists('Stride\\Async\\Db\\DatabaseFactory')) {
            return \Stride\Async\Db\DatabaseFactory::create($config, $connection);
        }

        return new PdoDatabase($config, $connection);
    }
}
