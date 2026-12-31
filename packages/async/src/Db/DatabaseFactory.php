<?php

declare(strict_types=1);

namespace Stride\Async\Db;

use Stride\Async\Async;
use Stride\Async\Pool\PoolConfig;
use Stride\Config\Config;
use Stride\Db\Database;
use Stride\Db\DatabaseConfig;
use Stride\Db\PdoDatabase;

/**
 * Option B database factory: returns plain PdoDatabase on sync runtimes and
 * PooledPdoDatabase automatically when an async runtime is active.
 */
final class DatabaseFactory
{
    private function __construct() {}

    public static function create(Config $config, ?string $connection = null): Database
    {
        $poolEnabled = $config->get('database.pool.enabled', true) !== false;
        if (!Async::isAsync() || !$poolEnabled) {
            return new PdoDatabase($config, $connection);
        }

        $dbConfig = DatabaseConfig::fromConfig($config, $connection);
        $poolConfig = PoolConfig::fromConfig($config, 'database.pool');
        if (strcasecmp(trim($dbConfig->dsn), 'sqlite::memory:') === 0 && $config->get('database.pool.max') === null) {
            $poolConfig = new PoolConfig(
                min: min($poolConfig->min, 1),
                max: 1,
                borrowTimeoutMs: $poolConfig->borrowTimeoutMs,
                idleTimeoutSeconds: $poolConfig->idleTimeoutSeconds,
                maxLifetimeSeconds: $poolConfig->maxLifetimeSeconds,
            );
        }

        return new PooledPdoDatabase($config, $poolConfig, $connection);
    }
}
