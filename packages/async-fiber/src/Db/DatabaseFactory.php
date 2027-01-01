<?php

declare(strict_types=1);

namespace Stride\AsyncFiber\Db;

use Amp\Mysql\MysqlConfig;
use Amp\Mysql\MysqlConnectionPool;
use Amp\Postgres\PostgresConfig;
use Amp\Postgres\PostgresConnectionPool;
use InvalidArgumentException;
use Stride\Config\Config;
use Stride\Db\ConnectionException;
use Stride\Db\Database;
use Stride\Db\DatabaseConfig;

final class DatabaseFactory
{
    private function __construct() {}

    public static function create(Config $config, ?string $connection = null): Database
    {
        $database = DatabaseConfig::fromConfig($config, $connection);
        if ($database->options !== []) {
            throw new ConnectionException('Fiber database adapters do not support PDO driver options.');
        }

        $parts = self::parseDsn($database->dsn);
        $poolMin = self::integer($config->get('database.pool.min', 0), 'database.pool.min');
        if ($poolMin !== 0) {
            throw new ConnectionException('Fiber SQL pools do not support a configured database.pool.min value.');
        }
        $borrowTimeout = self::integer($config->get('database.pool.borrow_timeout_ms', 5_000), 'database.pool.borrow_timeout_ms');
        if ($borrowTimeout !== 5_000) {
            throw new ConnectionException('Fiber SQL pools do not support database.pool.borrow_timeout_ms.');
        }
        $maxLifetime = self::number($config->get('database.pool.max_lifetime_seconds', 1_800), 'database.pool.max_lifetime_seconds');
        if ($maxLifetime !== 1_800.0) {
            throw new ConnectionException('Fiber SQL pools do not support database.pool.max_lifetime_seconds.');
        }
        $maxConnections = self::integer($config->get('database.pool.max', 16), 'database.pool.max');
        if ($maxConnections < 1) {
            throw new ConnectionException('database.pool.max must be at least 1.');
        }

        $idleTimeout = (int) ceil(self::number(
            $config->get('database.pool.idle_timeout_seconds', 60),
            'database.pool.idle_timeout_seconds',
        ));
        if ($idleTimeout < 1) {
            throw new ConnectionException('Fiber SQL pools require database.pool.idle_timeout_seconds to be at least 1.');
        }

        try {
            if ($parts['driver'] === 'mysql') {
                if (!class_exists(MysqlConnectionPool::class)) {
                    throw new ConnectionException('The amphp/mysql package is required for Fiber MySQL connections.');
                }

                $mysqlConfig = new MysqlConfig(
                    host: $parts['host'],
                    port: $parts['port'],
                    user: $database->username,
                    password: $database->password,
                    database: $parts['database'],
                );
                if ($parts['charset'] !== null) {
                    $mysqlConfig = $mysqlConfig->withCharset($parts['charset'], MysqlConfig::DEFAULT_COLLATE);
                }

                return new AmpDatabase(
                    new MysqlConnectionPool($mysqlConfig, $maxConnections, $idleTimeout),
                    'mysql',
                );
            }

            if (!class_exists(PostgresConnectionPool::class)) {
                throw new ConnectionException('The amphp/postgres package is required for Fiber PostgreSQL connections.');
            }

            $postgresConfig = new PostgresConfig(
                host: $parts['host'],
                port: $parts['port'],
                user: $database->username,
                password: $database->password,
                database: $parts['database'],
                applicationName: $parts['application_name'],
                sslMode: $parts['sslmode'],
            );

            return new AmpDatabase(
                new PostgresConnectionPool($postgresConfig, $maxConnections, $idleTimeout),
                'pgsql',
            );
        } catch (ConnectionException $error) {
            throw $error;
        } catch (\Error|InvalidArgumentException $error) {
            throw new ConnectionException(
                "Invalid Fiber database configuration [{$database->name}]: " . $error->getMessage(),
                0,
                $error,
            );
        }
    }

    /**
     * @return array{driver: 'mysql'|'pgsql', host: string, port: int, database: ?string, charset: ?string, sslmode: ?string, application_name: ?string}
     */
    private static function parseDsn(string $dsn): array
    {
        $separator = strpos($dsn, ':');
        if ($separator === false) {
            throw new ConnectionException('Fiber database DSN must use mysql: or pgsql:.');
        }

        $driver = strtolower(substr($dsn, 0, $separator));
        if ($driver === 'postgres') {
            $driver = 'pgsql';
        }
        if (!in_array($driver, ['mysql', 'pgsql'], true)) {
            throw new ConnectionException("Fiber database adapters do not support the [{$driver}] driver.");
        }

        $values = [];
        $body = substr($dsn, $separator + 1);
        foreach (explode(';', $body) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (!str_contains($part, '=')) {
                throw new ConnectionException("Invalid {$driver} DSN component [{$part}].");
            }
            [$key, $value] = array_map('trim', explode('=', $part, 2));
            $key = strtolower($key);
            if ($key === '' || $value === '' || array_key_exists($key, $values)) {
                throw new ConnectionException("Invalid or duplicate {$driver} DSN component [{$key}].");
            }
            $values[$key] = $value;
        }

        $allowed = $driver === 'mysql'
            ? ['host', 'port', 'dbname', 'charset', 'unix_socket']
            : ['host', 'port', 'dbname', 'sslmode', 'application_name'];
        $unknown = array_diff(array_keys($values), $allowed);
        if ($unknown !== []) {
            throw new ConnectionException(
                'Unsupported ' . $driver . ' DSN option(s): ' . implode(', ', $unknown) . '.',
            );
        }
        if (isset($values['host'], $values['unix_socket'])) {
            throw new ConnectionException('MySQL DSN cannot specify both host and unix_socket.');
        }

        $host = $values['unix_socket'] ?? $values['host'] ?? '127.0.0.1';

        $port = $driver === 'mysql' ? 3306 : 5432;
        if (isset($values['port'])) {
            if (!ctype_digit($values['port']) || (int) $values['port'] < 1 || (int) $values['port'] > 65_535) {
                throw new ConnectionException("The {$driver} DSN port must be between 1 and 65535.");
            }
            $port = (int) $values['port'];
        }

        return [
            'driver' => $driver,
            'host' => $host,
            'port' => $port,
            'database' => $values['dbname'] ?? null,
            'charset' => $values['charset'] ?? null,
            'sslmode' => $values['sslmode'] ?? null,
            'application_name' => $values['application_name'] ?? null,
        ];
    }

    private static function integer(mixed $value, string $name): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new ConnectionException("{$name} must be an integer.");
    }

    private static function number(mixed $value, string $name): float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        throw new ConnectionException("{$name} must be numeric.");
    }
}
