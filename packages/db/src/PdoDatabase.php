<?php

declare(strict_types=1);

namespace Stride\Db;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Stride\Config\Config;
use Throwable;

/**
 * Lazy PDO-backed Database. Safe as a worker singleton (reconnects once after
 * a connection drop) and as an FPM per-request service.
 *
 * DI: register this class as a provider and bind Database::class to it.
 * It reads the default connection from config (database.*).
 */
final class PdoDatabase implements Database
{
    /** Upper bound on cached prepared statements (one per distinct SQL text). */
    private const STATEMENT_CACHE_LIMIT = 64;

    private ?PDO $pdo = null;
    private bool $inTransaction = false;
    private DatabaseConfig $config;

    /** @var array<string, PDOStatement> */
    private array $statements = [];

    public function __construct(Config $config, ?string $connection = null)
    {
        self::assertBlockingIoAllowed();
        $this->config = DatabaseConfig::fromConfig($config, $connection);
    }

    public static function fromConfig(Config $config, ?string $connection = null): self
    {
        return new self($config, $connection);
    }

    public function withNewConnection(): self
    {
        $clone = clone $this;
        $clone->pdo = null;
        $clone->inTransaction = false;
        $clone->statements = [];

        return $clone;
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    /**
     * @param array<int|string, mixed> $options
     */
    public static function fromDsn(string $dsn, ?string $username = null, ?string $password = null, array $options = [], string $name = 'default'): self
    {
        $self = new self(new Config(['database' => ['connections' => [$name => [
            'dsn' => $dsn,
            'username' => $username,
            'password' => $password,
            'options' => $options,
        ]], 'default' => $name]]));
        return $self;
    }

    public function driverName(): string
    {
        if ($this->pdo instanceof PDO) {
            $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            return is_string($driver) ? strtolower($driver) : '';
        }

        // parse the DSN scheme prefix so dialect selection never triggers a lazy connect
        $dsn = $this->config->dsn;
        $colon = strpos($dsn, ':');
        if ($colon !== false && $colon > 0) {
            $scheme = strtolower(trim(substr($dsn, 0, $colon)));
            if ($scheme !== '' && $scheme !== 'uri') {
                return $scheme;
            }
        }

        $driver = $this->connection()->getAttribute(PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? strtolower($driver) : '';
    }

    public function connection(): PDO
    {
        self::assertBlockingIoAllowed();
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $options = $this->config->options + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            $this->pdo = new PDO($this->config->dsn, $this->config->username, $this->config->password, $options);
        } catch (PDOException $e) {
            $this->pdo = null;
            throw new ConnectionException("Database [{$this->config->name}] connection failed: " . $e->getMessage(), 0, $e);
        }

        return $this->pdo;
    }

    private static function assertBlockingIoAllowed(): void
    {
        if (class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync()
            && get_class(\Stride\Async\Async::runtime()) === 'Stride\\AsyncFiber\\FiberRuntime') {
            throw new RuntimeException(
                'PdoDatabase uses blocking PDO and cannot run under FiberRuntime; install an async-fiber database adapter or select a non-Fiber runtime.',
            );
        }
    }

    public function disconnect(): void
    {
        $this->pdo = null;
        $this->inTransaction = false;
        $this->statements = [];
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params, static fn (PDOStatement $stmt): mixed => $stmt->fetch(), true);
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
        $rows = $this->run($sql, $params, static fn (PDOStatement $stmt): mixed => $stmt->fetchAll(), true);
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
        $this->run($sql, $params, static fn (PDOStatement $stmt): bool => true);
        try {
            $id = $this->connection()->lastInsertId();
        } catch (PDOException $e) {
            throw new DatabaseException('Database did not return a last insert id: ' . $e->getMessage(), 0, $e);
        }
        if (is_string($id)) {
            return $id;
        }
        throw new DatabaseException('Database did not return a last insert id.');
    }

    public function transaction(callable $work): mixed
    {
        $pdo = $this->openTransaction();

        try {
            $result = $work($this);
            // mysql DDL implicitly commits the active transaction
            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                    // connection may be gone; drop it so next use reconnects
                    $this->disconnect();
                }
            }
            if ($e instanceof PDOException) {
                throw new QueryException('Transaction failed: ' . $e->getMessage(), '<transaction>', [], $e);
            }
            throw $e;
        } finally {
            $this->inTransaction = false;
        }
    }

    private function openTransaction(bool $retry = true): PDO
    {
        $pdo = $this->connection();
        if ($this->inTransaction || $pdo->inTransaction()) {
            throw new DatabaseException('Nested transactions are not supported by PdoDatabase v1.');
        }

        try {
            $pdo->beginTransaction();
            $this->inTransaction = true;

            return $pdo;
        } catch (PDOException $e) {
            if ($retry && $this->isConnectionLost($e)) {
                $this->disconnect();

                return $this->openTransaction(retry: false);
            }
            throw new QueryException('Transaction failed: ' . $e->getMessage(), '<transaction>', [], $e);
        }
    }

    /**
     * @template T
     * @param array<int|string, mixed> $params
     * @param callable(PDOStatement): T $read
     * @param bool $retryable true for idempotent reads (safe to replay after a dropped connection)
     * @return T
     */
    private function run(string $sql, array $params, callable $read, bool $retryable = false): mixed
    {
        $attempt = 0;
        do {
            $attempt++;
            $executed = false;
            $stmt = null;
            try {
                $stmt = $this->statements[$sql] ?? null;
                if ($stmt instanceof PDOStatement) {
                    // promote on hit so hot queries stay in the bounded cache
                    unset($this->statements[$sql]);
                    $this->statements[$sql] = $stmt;
                } else {
                    $stmt = $this->remember($sql, $this->connection()->prepare($sql));
                }
                $this->bind($stmt, $params);
                $executed = true; // retrying a write past this point could apply it twice
                $stmt->execute();
                try {
                    return $read($stmt);
                } finally {
                    // Release the cursor (and SQLite's table locks) so cached
                    // statements never block later schema changes.
                    $stmt->closeCursor();
                }
            } catch (PDOException $e) {
                $inTx = $this->inTransaction;
                $canRetry = $attempt === 1
                    && !$inTx
                    && $this->isConnectionLost($e)
                    && ($retryable || !$executed);
                if ($canRetry) {
                    $this->disconnect();
                    continue;
                }
                if ($stmt instanceof PDOStatement) {
                    try {
                        $stmt->closeCursor();
                    } catch (Throwable) {
                        // ignore cleanup errors while reporting the query failure
                    }
                }
                throw new QueryException('Database query failed: ' . $e->getMessage(), $sql, $params, $e);
            }
        } while ($attempt < 2);

        throw new QueryException('Database query failed after reconnect.', $sql, $params); // @codeCoverageIgnore
    }

    /**
     * Store a prepared statement in the bounded per-SQL cache, evicting the
     * oldest entry when full. Statements are dropped with the connection.
     */
    private function remember(string $sql, PDOStatement $stmt): PDOStatement
    {
        if (count($this->statements) >= self::STATEMENT_CACHE_LIMIT) {
            $oldest = array_key_first($this->statements);
            if ($oldest !== null) {
                unset($this->statements[$oldest]);
            }
        }

        return $this->statements[$sql] = $stmt;
    }

    /** @param array<int|string, mixed> $params */
    private function bind(PDOStatement $stmt, array $params): void
    {
        $positional = array_is_list($params);
        $i = 1;
        foreach ($params as $key => $value) {
            $name = $positional ? $i++ : (is_string($key) && str_starts_with($key, ':') ? $key : ':' . (string) $key);
            // Normalize rich PHP values to bindable scalars.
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

    private function isConnectionLost(PDOException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? (string) $e->getCode();
        $msg = strtolower($e->getMessage());

        // SQLSTATE class 08 = connection exception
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
}
