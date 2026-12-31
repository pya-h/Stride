<?php

declare(strict_types=1);

namespace Stride\Async\Db;

use Closure;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;
use Stride\Async\Context;
use Stride\Async\Pool\ConnectionPool;
use Stride\Async\Pool\PoolConfig;
use Stride\Config\Config;
use Stride\Db\ConnectionException;
use Stride\Db\Database;
use Stride\Db\DatabaseConfig;
use Stride\Db\DatabaseException;
use Stride\Db\QueryException;
use Throwable;
use WeakMap;

/**
 * Option B pooled PDO Database for coroutine runtimes. Implements the exact same
 * direct-style Stride\Db\Database contract as PdoDatabase while borrowing one
 * connection per operation (or pinning one connection for a transaction).
 */
final class PooledPdoDatabase implements Database
{
    private const STATEMENT_CACHE_LIMIT = 64;

    private readonly DatabaseConfig $config;
    private readonly PoolConfig $poolConfig;

    /** @var ConnectionPool<PDO> */
    private readonly ConnectionPool $pool;

    /** @var WeakMap<PDO, array<string, PDOStatement>> */
    private WeakMap $statementCaches;

    private readonly string $txContextKey;
    private readonly string $driver;

    /**
     * @param (callable(): PDO)|null $connector
     */
    public function __construct(
        Config $config,
        ?PoolConfig $poolConfig = null,
        ?string $connection = null,
        ?callable $connector = null,
    ) {
        $this->config = DatabaseConfig::fromConfig($config, $connection);
        $this->poolConfig = $poolConfig ?? PoolConfig::fromConfig($config, 'database.pool');
        $this->driver = self::parseDriverFromDsn($this->config->dsn);

        // each sqlite::memory: connection creates an isolated empty database
        if (self::isInMemorySqlite($this->config->dsn) && $this->poolConfig->max > 1) {
            throw new InvalidArgumentException(
                'PooledPdoDatabase cannot use pool max > 1 with sqlite::memory: (each connection sees a separate database).',
            );
        }

        $this->statementCaches = new WeakMap();
        $this->txContextKey = 'tx_pdo_' . spl_object_id($this);

        $factory = $connector !== null
            ? ($connector instanceof Closure ? $connector : Closure::fromCallable($connector))
            : fn (): PDO => $this->openPdo();

        $this->pool = new ConnectionPool(
            $this->poolConfig,
            $factory,
            healthCheck: static function (PDO $pdo): bool {
                try {
                    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== false;
                } catch (Throwable) {
                    return false;
                }
            },
        );
    }

    public static function fromConfig(Config $config, ?string $connection = null): self
    {
        return new self($config, null, $connection);
    }

    /**
     * @param array<int|string, mixed> $options
     */
    public static function fromDsn(
        string $dsn,
        ?string $username = null,
        ?string $password = null,
        ?PoolConfig $poolConfig = null,
        array $options = [],
        string $name = 'default',
    ): self {
        $config = new Config([
            'database' => [
                'default' => $name,
                'connections' => [
                    $name => [
                        'dsn' => $dsn,
                        'username' => $username,
                        'password' => $password,
                        'options' => $options,
                    ],
                ],
            ],
        ]);

        return new self($config, $poolConfig, $name);
    }

    public function warm(): void
    {
        $this->pool->warm();
    }

    public function close(): void
    {
        $this->pool->close();
    }

    /** @return array{active: int, idle: int, waiters: int, created: int, discarded: int, max: int} */
    public function poolStats(): array
    {
        return $this->pool->stats();
    }

    public function inTransaction(): bool
    {
        return Context::getLocal($this->txContextKey) instanceof PDO;
    }

    public function driverName(): string
    {
        if ($this->driver !== '') {
            return $this->driver;
        }

        return $this->withBorrowed(static function (PDO $pdo): string {
            $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            return is_string($driver) ? strtolower($driver) : '';
        }, retryable: true);
    }

    public function connection(): PDO
    {
        throw new DatabaseException(
            'Raw connection() is not supported on PooledPdoDatabase because it would leak a pooled socket; '
            . 'use driverName() for dialect checks or transaction() for scoped work.',
        );
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params, static fn (PDOStatement $stmt): mixed => $stmt->fetch(), retryable: true);
        if ($row === false || $row === null) {
            return null;
        }
        if (!is_array($row)) {
            throw new QueryException('Expected row array from fetchOne().', $sql, $params);
        }

        /** @var array<string, mixed> $row */
        return $row;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $rows = $this->run($sql, $params, static fn (PDOStatement $stmt): mixed => $stmt->fetchAll(), retryable: true);
        if (!is_array($rows)) {
            throw new QueryException('Expected row list from fetchAll().', $sql, $params);
        }

        /** @var list<array<string, mixed>> $rows */
        return $rows;
    }

    public function execute(string $sql, array $params = []): int
    {
        return (int) $this->run($sql, $params, static fn (PDOStatement $stmt): int => $stmt->rowCount());
    }

    public function insert(string $sql, array $params = []): string
    {
        return $this->withPinnedOrBorrowed(function (PDO $pdo) use ($sql, $params): string {
            $this->runOnPdo($pdo, $sql, $params, static fn (PDOStatement $stmt): bool => true);
            try {
                $id = $pdo->lastInsertId();
            } catch (PDOException $e) {
                throw new DatabaseException('Database did not return a last insert id: ' . $e->getMessage(), 0, $e);
            }
            if (is_string($id)) {
                return $id;
            }
            throw new DatabaseException('Database did not return a last insert id.');
        });
    }

    public function transaction(callable $work): mixed
    {
        if (Context::getLocal($this->txContextKey) instanceof PDO) {
            throw new DatabaseException('Nested transactions are not supported by PooledPdoDatabase.');
        }

        $attempt = 0;
        do {
            $attempt++;
            $pdo = $this->pool->borrow();
            $discard = false;
            $begun = false;

            try {
                if ($pdo->inTransaction()) {
                    $discard = true;
                    throw new DatabaseException('Pooled connection unexpectedly had an active transaction.');
                }

                try {
                    $pdo->beginTransaction();
                    $begun = true;
                } catch (PDOException $e) {
                    $discard = true;
                    if ($attempt === 1 && self::isConnectionLost($e)) {
                        continue;
                    }
                    throw new QueryException('Transaction failed: ' . $e->getMessage(), '<transaction>', [], $e);
                }

                // coroutine-local so child coroutines never inherit a parent transaction socket
                Context::setLocal($this->txContextKey, $pdo);
                $result = $work($this);
                // mysql DDL implicitly commits the active transaction
                if ($pdo->inTransaction()) {
                    $pdo->commit();
                }

                return $result;
            } catch (Throwable $e) {
                if ($begun && $pdo->inTransaction()) {
                    try {
                        $pdo->rollBack();
                    } catch (Throwable) {
                        $discard = true;
                    }
                }
                if ($e instanceof PDOException) {
                    $discard = $discard || self::isConnectionLost($e);
                    throw new QueryException('Transaction failed: ' . $e->getMessage(), '<transaction>', [], $e);
                }
                $previous = $e->getPrevious();
                if ($previous instanceof PDOException && self::isConnectionLost($previous)) {
                    $discard = true;
                }
                throw $e;
            } finally {
                Context::forgetLocal($this->txContextKey);
                try {
                    $discard = $discard || $pdo->inTransaction();
                } catch (Throwable) {
                    $discard = true;
                }
                $this->pool->release($pdo, $discard);
            }
        } while ($attempt < 2);

        throw new QueryException('Transaction failed after reconnect.', '<transaction>', []); // @codeCoverageIgnore
    }

    /**
     * @template T
     * @param array<int|string, mixed> $params
     * @param callable(PDOStatement): T $read
     * @return T
     */
    private function run(string $sql, array $params, callable $read, bool $retryable = false): mixed
    {
        return $this->withPinnedOrBorrowed(
            fn (PDO $pdo): mixed => $this->runOnPdo($pdo, $sql, $params, $read),
            retryable: $retryable,
        );
    }

    /**
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    private function withPinnedOrBorrowed(callable $work, bool $retryable = false): mixed
    {
        $pinned = Context::getLocal($this->txContextKey);
        if ($pinned instanceof PDO) {
            return $work($pinned);
        }

        return $this->withBorrowed($work, $retryable);
    }

    /**
     * @template T
     * @param callable(PDO): T $work
     * @return T
     */
    private function withBorrowed(callable $work, bool $retryable = false): mixed
    {
        $attempt = 0;
        do {
            $attempt++;
            $pdo = $this->pool->borrow();
            $discard = false;

            try {
                return $work($pdo);
            } catch (QueryException|DatabaseException $e) {
                $previous = $e->getPrevious();
                if ($previous instanceof PDOException && self::isConnectionLost($previous)) {
                    $discard = true;
                    if ($attempt === 1 && $retryable) {
                        continue;
                    }
                }
                throw $e;
            } catch (PDOException $e) {
                if (self::isConnectionLost($e)) {
                    $discard = true;
                    if ($attempt === 1 && $retryable) {
                        continue;
                    }
                }
                throw $e;
            } catch (Throwable $e) {
                $discard = $pdo->inTransaction();
                throw $e;
            } finally {
                $this->pool->release($pdo, $discard);
            }
        } while ($attempt < 2);

        throw new QueryException('Database query failed after reconnect.', '<pooled>', []); // @codeCoverageIgnore
    }

    /**
     * @template T
     * @param array<int|string, mixed> $params
     * @param callable(PDOStatement): T $read
     * @return T
     */
    private function runOnPdo(PDO $pdo, string $sql, array $params, callable $read): mixed
    {
        $stmt = null;
        try {
            $cache = $this->statementCaches[$pdo] ?? [];
            $stmt = $cache[$sql] ?? null;
            if ($stmt instanceof PDOStatement) {
                unset($cache[$sql]);
                $cache[$sql] = $stmt;
                $this->statementCaches[$pdo] = $cache;
            } else {
                $stmt = $pdo->prepare($sql);
                if (count($cache) >= self::STATEMENT_CACHE_LIMIT) {
                    $oldest = array_key_first($cache);
                    if ($oldest !== null) {
                        unset($cache[$oldest]);
                    }
                }
                $cache[$sql] = $stmt;
                $this->statementCaches[$pdo] = $cache;
            }

            self::bind($stmt, $params);
            $stmt->execute();
            try {
                return $read($stmt);
            } finally {
                $stmt->closeCursor();
            }
        } catch (PDOException $e) {
            if ($stmt instanceof PDOStatement) {
                try {
                    $stmt->closeCursor();
                } catch (Throwable) {
                    // ignore cleanup failure while reporting query error
                }
            }
            throw new QueryException('Database query failed: ' . $e->getMessage(), $sql, $params, $e);
        }
    }

    private function openPdo(): PDO
    {
        $options = $this->config->options + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            return new PDO($this->config->dsn, $this->config->username, $this->config->password, $options);
        } catch (PDOException $e) {
            throw new ConnectionException("Database [{$this->config->name}] connection failed: " . $e->getMessage(), 0, $e);
        }
    }

    /** @param array<int|string, mixed> $params */
    private static function bind(PDOStatement $stmt, array $params): void
    {
        $positional = array_is_list($params);
        $i = 1;
        foreach ($params as $key => $value) {
            $name = $positional ? $i++ : (is_string($key) && str_starts_with($key, ':') ? $key : ':' . (string) $key);
            if ($value instanceof \BackedEnum) {
                $value = $value->value;
            } elseif ($value instanceof \DateTimeInterface) {
                $value = $value->format('Y-m-d H:i:s');
            } elseif ($value instanceof \Stringable) {
                $value = (string) $value;
            }
            $type = match (true) {
                is_int($value) => PDO::PARAM_INT,
                is_bool($value) => PDO::PARAM_BOOL,
                $value === null => PDO::PARAM_NULL,
                is_resource($value) => PDO::PARAM_LOB,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($name, $value, $type);
        }
    }

    private static function isConnectionLost(PDOException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();
        $msg = strtolower($e->getMessage());

        if (is_string($sqlState) && str_starts_with($sqlState, '08')) {
            return true;
        }

        foreach (['server has gone away', 'lost connection', 'connection refused', 'connection reset', 'broken pipe', 'no connection to the server', 'terminating connection', 'connection timed out', 'the database system is starting up', 'ssl connection has been closed'] as $needle) {
            if (str_contains($msg, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function parseDriverFromDsn(string $dsn): string
    {
        $colon = strpos($dsn, ':');
        if ($colon === false || $colon === 0) {
            return '';
        }

        $scheme = strtolower(trim(substr($dsn, 0, $colon)));

        return $scheme === 'uri' ? '' : $scheme;
    }

    private static function isInMemorySqlite(string $dsn): bool
    {
        return strcasecmp(trim($dsn), 'sqlite::memory:') === 0;
    }
}
