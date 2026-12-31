<?php

declare(strict_types=1);

namespace Stride\Queue\Drivers;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Stride\Config\Config;
use Stride\Db\Database;
use Stride\Queue\QueueDriver;
use Stride\Queue\QueueLeaseException;
use Stride\Queue\QueueMessage;

final class DatabaseQueueDriver implements QueueDriver
{
    private readonly string $table;

    private ?string $driver = null;

    private ?string $quotedTable = null;

    public function __construct(private readonly Database $database, Config $config)
    {
        $queueConfig = $config->get('queue', []);
        if (!is_array($queueConfig)) {
            throw new InvalidArgumentException('Queue configuration must be an array.');
        }
        $table = array_key_exists('table', $queueConfig) ? $queueConfig['table'] : 'stride_queue_jobs';
        if (!is_string($table) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,47}$/', $table) !== 1) {
            throw new InvalidArgumentException('Queue table must be a simple SQL identifier of at most 48 characters.');
        }
        $this->table = $table;
    }

    public function install(): void
    {
        $driver = $this->driverName();
        if (!in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw new RuntimeException('Database queue driver does not support PDO driver: ' . $driver);
        }
        $table = self::quoteIdentifier($this->table, $driver);

        $this->database->execute(
            'CREATE TABLE IF NOT EXISTS ' . $table . ' ('
            . 'id VARCHAR(64) PRIMARY KEY, '
            . 'queue_name VARCHAR(128) NOT NULL, '
            . 'job_type VARCHAR(512) NOT NULL, '
            . 'payload TEXT NOT NULL, '
            . 'attempts INTEGER NOT NULL, '
            . 'available_at BIGINT NOT NULL, '
            . 'reserved_by VARCHAR(255) NULL, '
            . 'reserved_until BIGINT NULL, '
            . 'failed_at BIGINT NULL, '
            . 'last_error TEXT NULL, '
            . 'created_at BIGINT NOT NULL'
            . ')',
        );
        $this->installIndex();
    }

    public function enqueue(string $id, string $queue, string $job, string $payload, int $availableAt): void
    {
        if ($id === '' || strlen($id) > 64 || $queue === '' || strlen($queue) > 128 || $job === '' || strlen($job) > 512) {
            throw new InvalidArgumentException('Queue message id, queue and job type must fit their storage limits.');
        }

        $this->database->execute(
            'INSERT INTO ' . $this->tableSql()
            . ' (id, queue_name, job_type, payload, attempts, available_at, reserved_by, reserved_until, failed_at, last_error, created_at)'
            . ' VALUES (?, ?, ?, ?, 0, ?, NULL, NULL, NULL, NULL, ?)',
            [$id, $queue, $job, $payload, $availableAt, time()],
        );
    }

    public function reserve(string $queue, string $worker, int $leaseSeconds): ?QueueMessage
    {
        if ($queue === '' || $worker === '' || strlen($worker) > 255 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('Queue name and worker must be valid, and lease must be positive.');
        }

        while (true) {
            $now = time();
            $row = $this->database->fetchOne(
                'SELECT id FROM ' . $this->tableSql()
                . ' WHERE queue_name = ? AND failed_at IS NULL AND available_at <= ?'
                . ' AND (reserved_until IS NULL OR reserved_until <= ?)'
                . ' ORDER BY available_at, created_at, id LIMIT 1',
                [$queue, $now, $now],
            );
            $id = $row['id'] ?? null;
            if (!is_string($id)) {
                return null;
            }

            $reservedUntil = self::addSeconds($now, $leaseSeconds);
            $claimed = $this->database->execute(
                'UPDATE ' . $this->tableSql()
                . ' SET attempts = attempts + 1, reserved_by = ?, reserved_until = ?'
                . ' WHERE id = ? AND queue_name = ? AND failed_at IS NULL AND available_at <= ?'
                . ' AND (reserved_until IS NULL OR reserved_until <= ?)',
                [$worker, $reservedUntil, $id, $queue, $now, $now],
            );
            if ($claimed !== 1) {
                continue;
            }

            $message = $this->database->fetchOne(
                'SELECT id, queue_name, job_type, payload, attempts FROM ' . $this->tableSql()
                . ' WHERE id = ? AND reserved_by = ? AND reserved_until = ?',
                [$id, $worker, $reservedUntil],
            );
            if ($message === null) {
                throw new RuntimeException('Claimed queue message could not be read: ' . $id);
            }

            return new QueueMessage(
                self::stringColumn($message, 'id'),
                self::stringColumn($message, 'queue_name'),
                self::stringColumn($message, 'job_type'),
                self::stringColumn($message, 'payload'),
                self::intColumn($message, 'attempts'),
            );
        }
    }

    public function acknowledge(string $id, string $worker): void
    {
        $changed = $this->database->execute(
            'DELETE FROM ' . $this->tableSql() . ' WHERE id = ? AND reserved_by = ? AND reserved_until > ? AND failed_at IS NULL',
            [$id, $worker, time()],
        );
        if ($changed !== 1) {
            throw new QueueLeaseException('Queue message lease is no longer owned by worker: ' . $id);
        }
    }

    public function release(string $id, string $worker, int $availableAt, string $error): void
    {
        $changed = $this->database->execute(
            'UPDATE ' . $this->tableSql()
            . ' SET available_at = ?, reserved_by = NULL, reserved_until = NULL, last_error = ?'
            . ' WHERE id = ? AND reserved_by = ? AND reserved_until > ? AND failed_at IS NULL',
            [$availableAt, $error, $id, $worker, time()],
        );
        if ($changed !== 1) {
            throw new QueueLeaseException('Queue message lease is no longer owned by worker: ' . $id);
        }
    }

    public function fail(string $id, string $worker, int $failedAt, string $error): void
    {
        $changed = $this->database->execute(
            'UPDATE ' . $this->tableSql()
            . ' SET failed_at = ?, reserved_by = NULL, reserved_until = NULL, last_error = ?'
            . ' WHERE id = ? AND reserved_by = ? AND reserved_until > ? AND failed_at IS NULL',
            [$failedAt, $error, $id, $worker, time()],
        );
        if ($changed !== 1) {
            throw new QueueLeaseException('Queue message lease is no longer owned by worker: ' . $id);
        }
    }

    private function installIndex(): void
    {
        $index = $this->table . '_ready_idx';
        $driver = $this->driverName();
        $exists = match ($driver) {
            'sqlite' => $this->database->fetchOne(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND name = ? AND tbl_name = ?",
                [$index, $this->table],
            ) !== null,
            'pgsql' => self::intColumn(
                $this->database->fetchOne(
                    'SELECT COUNT(*) AS count FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
                    [$this->table, $index],
                ) ?? [],
                'count',
            ) > 0,
            'mysql' => self::intColumn(
                $this->database->fetchOne(
                    'SELECT COUNT(*) AS count FROM information_schema.statistics'
                    . ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                    [$this->table, $index],
                ) ?? [],
                'count',
            ) > 0,
            default => false,
        };
        if (!$exists) {
            $this->database->execute(
                'CREATE INDEX ' . self::quoteIdentifier($index, $driver) . ' ON '
                . self::quoteIdentifier($this->table, $driver)
                . ' (queue_name, failed_at, available_at, reserved_until)',
            );
        }
    }

    private function tableSql(): string
    {
        return $this->quotedTable ??= self::quoteIdentifier($this->table, $this->driverName());
    }

    private static function quoteIdentifier(string $identifier, string $driver): string
    {
        $quote = $driver === 'mysql' ? '`' : '"';

        return $quote . $identifier . $quote;
    }

    private function driverName(): string
    {
        if ($this->driver === null) {
            $driver = $this->database->connection()->getAttribute(PDO::ATTR_DRIVER_NAME);
            $this->driver = is_string($driver) ? $driver : '';
        }

        return $this->driver;
    }

    /** @param array<string, mixed> $row */
    private static function stringColumn(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new RuntimeException('Queue database returned an invalid ' . $column . ' value.');
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function intColumn(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            throw new RuntimeException('Queue database returned an invalid ' . $column . ' value.');
        }

        return (int) $value;
    }

    private static function addSeconds(int $now, int $seconds): int
    {
        return $seconds > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $seconds;
    }
}
