<?php

declare(strict_types=1);

namespace Stride\Db;

use PDO;
use PDOException;
use PDOStatement;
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
    private ?PDO $pdo = null;
    private bool $inTransaction = false;
    private DatabaseConfig $config;

    public function __construct(Config $config)
    {
        $this->config = DatabaseConfig::fromConfig($config);
    }

    public static function fromConfig(Config $config, ?string $connection = null): self
    {
        $self = new self($config);
        if ($connection !== null) {
            $self->config = DatabaseConfig::fromConfig($config, $connection);
        }
        return $self;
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

    public function connection(): PDO
    {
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

    public function disconnect(): void
    {
        $this->pdo = null;
        $this->inTransaction = false;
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
        return array_values($rows);
    }

    public function execute(string $sql, array $params = []): int
    {
        return (int) $this->run($sql, $params, static fn (PDOStatement $stmt): int => $stmt->rowCount());
    }

    public function insert(string $sql, array $params = []): string
    {
        $this->run($sql, $params, static fn (PDOStatement $stmt): bool => true);
        $id = $this->connection()->lastInsertId();
        if (is_string($id)) {
            return $id;
        }
        throw new DatabaseException('Database did not return a last insert id.');
    }

    public function transaction(callable $work): mixed
    {
        $pdo = $this->connection();
        if ($this->inTransaction || $pdo->inTransaction()) {
            throw new DatabaseException('Nested transactions are not supported by PdoDatabase v1.');
        }

        try {
            $pdo->beginTransaction();
            $this->inTransaction = true;
            $result = $work($this);
            $pdo->commit();
            $this->inTransaction = false;
            return $result;
        } catch (Throwable $e) {
            $wasInTransaction = $this->inTransaction;
            $this->inTransaction = false;
            if ($wasInTransaction) {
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
            try {
                $stmt = $this->connection()->prepare($sql);
                $this->bind($stmt, $params);
                $executed = true; // retrying a write past this point could apply it twice
                $stmt->execute();
                return $read($stmt);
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
                throw new QueryException('Database query failed: ' . $e->getMessage(), $sql, $params, $e);
            }
        } while ($attempt < 2);

        throw new QueryException('Database query failed after reconnect.', $sql, $params); // @codeCoverageIgnore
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
