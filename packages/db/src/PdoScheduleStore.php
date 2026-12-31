<?php

declare(strict_types=1);

namespace Stride\Db;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use RuntimeException;
use Stride\Config\Config;
use Stride\Scheduler\ScheduleRunAttempt;
use Stride\Scheduler\ScheduleRunRecord;
use Stride\Scheduler\ScheduleStore;

final class PdoScheduleStore implements ScheduleStore
{
    private readonly string $table;
    private const MAX_ERROR_BYTES = 4096;

    private readonly string $driver;
    private readonly PdoDatabase $lockDatabase;

    /** @var array<string, true> */
    private array $heldLocks = [];

    private ?int $lockConnectionId = null;

    public function __construct(private readonly PdoDatabase $database, Config $config)
    {
        $schedulerConfig = $config->get('scheduler', []);
        if (!is_array($schedulerConfig)) {
            throw new \InvalidArgumentException('Scheduler configuration must be an array.');
        }
        $table = $schedulerConfig['table'] ?? 'stride_schedule_runs';
        if (!is_string($table) || preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,47}$/', $table) !== 1) {
            throw new \InvalidArgumentException('Scheduler table must be a simple SQL identifier of at most 48 characters.');
        }
        $this->table = $table;

        $driver = $this->driverName();
        if (!in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw new RuntimeException('Database scheduler does not support PDO driver: ' . $driver);
        }
        $this->driver = $driver;
        $this->lockDatabase = $driver === 'sqlite' ? $database : $database->withNewConnection();
    }

    public function install(): void
    {
        $this->database->execute(
            'CREATE TABLE IF NOT EXISTS ' . $this->tableSql() . ' ('
            . 'id VARCHAR(64) PRIMARY KEY, '
            . 'schedule_id VARCHAR(512) NOT NULL, '
            . 'scheduled_at BIGINT NOT NULL, '
            . 'status VARCHAR(16) NOT NULL, '
            . 'attempts INTEGER NOT NULL, '
            . 'next_attempt_at BIGINT NULL, '
            . 'started_at BIGINT NOT NULL, '
            . 'updated_at BIGINT NOT NULL, '
            . 'completed_at BIGINT NULL, '
            . 'last_error TEXT NULL'
            . ')',
        );
        $this->installDueIndex();
    }

    public function acquire(string $scheduleId): bool
    {
        if ($scheduleId === '' || strlen($scheduleId) > 512) {
            throw new \InvalidArgumentException('Schedule ID must be non-empty and at most 512 bytes.');
        }
        if (isset($this->heldLocks[$scheduleId])) {
            throw new \LogicException('Schedule lock is already held by this store: ' . $scheduleId);
        }
        if ($this->driver === 'sqlite') {
            $this->heldLocks[$scheduleId] = true;

            return true;
        }

        $connectionId = spl_object_id($this->lockDatabase->connection());
        if ($this->heldLocks !== [] && $this->lockConnectionId !== null && $this->lockConnectionId !== $connectionId) {
            $this->heldLocks = [];
            $this->lockConnectionId = null;
            throw new RuntimeException('Database scheduler lock session was reset; previously held locks were lost.');
        }

        if ($this->driver === 'mysql') {
            $row = $this->lockDatabase->fetchOne(
                'SELECT GET_LOCK(?, 0) AS acquired',
                [self::mysqlLockName($scheduleId)],
            );
        } else {
            [$first, $second] = self::postgresLockKey($scheduleId);
            $row = $this->lockDatabase->fetchOne(
                'SELECT pg_try_advisory_lock(?, ?) AS acquired',
                [$first, $second],
            );
        }
        $afterConnectionId = spl_object_id($this->lockDatabase->connection());
        if ($this->heldLocks !== [] && $afterConnectionId !== $connectionId) {
            $this->heldLocks = [];
            $this->lockConnectionId = null;
            throw new RuntimeException('Database scheduler lock session reconnected; previously held locks were lost.');
        }
        if ($row === null) {
            throw new RuntimeException('Database did not return a scheduler lock result.');
        }
        $value = $row['acquired'] ?? null;
        if (self::isTrue($value)) {
            $this->heldLocks[$scheduleId] = true;
            $this->lockConnectionId = $afterConnectionId;

            return true;
        }
        if (self::isFalse($value)) {
            return false;
        }

        throw new RuntimeException('Database returned an invalid scheduler lock result.');
    }

    public function release(string $scheduleId): void
    {
        if (!isset($this->heldLocks[$scheduleId])) {
            throw new \LogicException('Cannot release a scheduler lock that is not held: ' . $scheduleId);
        }
        unset($this->heldLocks[$scheduleId]);
        if ($this->driver === 'sqlite') {
            return;
        }

        $connectionId = spl_object_id($this->lockDatabase->connection());
        if ($this->lockConnectionId !== null && $this->lockConnectionId !== $connectionId) {
            $this->heldLocks = [];
            $this->lockConnectionId = null;
            throw new RuntimeException('Database scheduler lock ownership was lost: ' . $scheduleId);
        }

        if ($this->driver === 'mysql') {
            $row = $this->lockDatabase->fetchOne(
                'SELECT RELEASE_LOCK(?) AS released',
                [self::mysqlLockName($scheduleId)],
            );
        } else {
            [$first, $second] = self::postgresLockKey($scheduleId);
            $row = $this->lockDatabase->fetchOne(
                'SELECT pg_advisory_unlock(?, ?) AS released',
                [$first, $second],
            );
        }
        if ($this->heldLocks === []) {
            $this->lockConnectionId = null;
        }
        if ($row === null || !self::isTrue($row['released'] ?? null)) {
            throw new RuntimeException('Database scheduler lock ownership was lost: ' . $scheduleId);
        }
    }

    public function due(DateTimeImmutable $now): array
    {
        $rows = $this->database->fetchAll(
            'SELECT id, schedule_id, scheduled_at, attempts FROM ' . $this->tableSql()
            . ' WHERE status = ? OR (status = ? AND next_attempt_at <= ?)'
            . ' ORDER BY CASE WHEN status = ? THEN 0 ELSE 1 END, next_attempt_at, updated_at, id LIMIT 100',
            ['running', 'retry_wait', self::toMicroseconds($now), 'retry_wait'],
        );
        $records = [];
        foreach ($rows as $row) {
            $records[] = new ScheduleRunRecord(
                self::stringColumn($row, 'schedule_id'),
                self::stringColumn($row, 'id'),
                self::fromMicroseconds(self::intColumn($row, 'scheduled_at')),
                self::intColumn($row, 'attempts'),
            );
        }

        return $records;
    }

    public function claim(
        string $scheduleId,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
        int $maxRetries,
    ): ?ScheduleRunAttempt {
        if (!isset($this->heldLocks[$scheduleId])) {
            throw new \LogicException('Claiming a scheduled run requires its per-schedule lock.');
        }
        if (strlen($scheduleId) > 512) {
            throw new \InvalidArgumentException('Schedule ID must be at most 512 bytes.');
        }
        if ($maxRetries < 0 || $maxRetries > 100) {
            throw new \InvalidArgumentException('Scheduler retry count must be between 0 and 100.');
        }

        $id = self::runId($scheduleId, $scheduledAt);
        $nowValue = self::toMicroseconds($now);
        $scheduledValue = self::toMicroseconds($scheduledAt);
        $row = $this->database->fetchOne(
            'SELECT status, attempts, next_attempt_at, last_error FROM ' . $this->tableSql()
            . ' WHERE id = ?',
            [$id],
        );
        if ($row === null) {
            $this->database->execute(
                'INSERT INTO ' . $this->tableSql()
                . ' (id, schedule_id, scheduled_at, status, attempts, next_attempt_at, started_at, updated_at, completed_at, last_error)'
                . ' VALUES (?, ?, ?, ?, 1, NULL, ?, ?, NULL, NULL)',
                [$id, $scheduleId, $scheduledValue, 'running', $nowValue, $nowValue],
            );

            return new ScheduleRunAttempt($scheduleId, $id, $scheduledAt, 1);
        }

        $status = self::stringColumn($row, 'status');
        $attempts = self::intColumn($row, 'attempts');
        if ($status === 'succeeded' || $status === 'failed') {
            return null;
        }
        if ($status === 'retry_wait') {
            $nextAttemptAt = $row['next_attempt_at'] ?? null;
            if ($nextAttemptAt === null || self::intColumn($row, 'next_attempt_at') > $nowValue) {
                return null;
            }
        } elseif ($status !== 'running') {
            throw new RuntimeException('Database returned an invalid scheduler run status: ' . $status);
        }

        if ($attempts >= $maxRetries + 1) {
            $lastError = $row['last_error'] ?? null;
            $failure = is_string($lastError) && $lastError !== ''
                ? $lastError
                : 'Retry limit exhausted after an interrupted schedule attempt.';
            $changed = $this->database->execute(
                'UPDATE ' . $this->tableSql()
                . ' SET status = ?, next_attempt_at = NULL, completed_at = ?, updated_at = ?, last_error = ?'
                . ' WHERE id = ? AND attempts = ? AND status = ?',
                ['failed', $nowValue, $nowValue, $failure, $id, $attempts, $status],
            );
            if ($changed !== 1) {
                throw new RuntimeException('Unable to exhaust scheduler retry record: ' . $id);
            }

            return null;
        }

        $attempt = $attempts + 1;
        $changed = $this->database->execute(
            'UPDATE ' . $this->tableSql()
            . ' SET status = ?, attempts = ?, next_attempt_at = NULL, started_at = ?, updated_at = ?, completed_at = NULL'
            . ' WHERE id = ? AND attempts = ? AND status = ?',
            ['running', $attempt, $nowValue, $nowValue, $id, $attempts, $status],
        );
        if ($changed !== 1) {
            throw new RuntimeException('Unable to claim scheduler run: ' . $id);
        }

        return new ScheduleRunAttempt($scheduleId, $id, $scheduledAt, $attempt);
    }

    public function complete(ScheduleRunAttempt $attempt, DateTimeImmutable $completedAt): void
    {
        $changed = $this->database->execute(
            'UPDATE ' . $this->tableSql()
            . ' SET status = ?, next_attempt_at = NULL, completed_at = ?, updated_at = ?'
            . ' WHERE id = ? AND status = ? AND attempts = ?',
            ['succeeded', self::toMicroseconds($completedAt), self::toMicroseconds($completedAt), $attempt->runId, 'running', $attempt->attempt],
        );
        if ($changed !== 1) {
            throw new RuntimeException('Unable to complete scheduler run: ' . $attempt->runId);
        }
    }

    public function fail(
        ScheduleRunAttempt $attempt,
        DateTimeImmutable $failedAt,
        string $error,
        ?DateTimeImmutable $retryAt,
    ): void {
        $timestamp = self::toMicroseconds($failedAt);
        $status = $retryAt === null ? 'failed' : 'retry_wait';
        $completedAt = $retryAt === null ? $timestamp : null;
        $changed = $this->database->execute(
            'UPDATE ' . $this->tableSql()
            . ' SET status = ?, next_attempt_at = ?, completed_at = ?, updated_at = ?, last_error = ?'
            . ' WHERE id = ? AND status = ? AND attempts = ?',
            [
                $status,
                $retryAt === null ? null : self::toMicroseconds($retryAt),
                $completedAt,
                $timestamp,
                self::truncateUtf8($error, self::MAX_ERROR_BYTES),
                $attempt->runId,
                'running',
                $attempt->attempt,
            ],
        );
        if ($changed !== 1) {
            throw new RuntimeException('Unable to record scheduler failure: ' . $attempt->runId);
        }
    }

    public function discard(ScheduleRunRecord $record, DateTimeImmutable $at, string $reason): void
    {
        if (!isset($this->heldLocks[$record->scheduleId])) {
            throw new \LogicException('Discarding a scheduled run requires its per-schedule lock.');
        }
        $timestamp = self::toMicroseconds($at);
        $changed = $this->database->execute(
            'UPDATE ' . $this->tableSql()
            . ' SET status = ?, next_attempt_at = NULL, completed_at = ?, updated_at = ?, last_error = ?'
            . ' WHERE id = ? AND attempts = ? AND status IN (?, ?)',
            [
                'failed',
                $timestamp,
                $timestamp,
                self::truncateUtf8($reason, self::MAX_ERROR_BYTES),
                $record->runId,
                $record->attempts,
                'running',
                'retry_wait',
            ],
        );
        if ($changed > 1) {
            throw new RuntimeException('Multiple scheduler records were discarded for run: ' . $record->runId);
        }
    }

    public function pruneCompletedBefore(DateTimeImmutable $before): int
    {
        return $this->database->execute(
            'DELETE FROM ' . $this->tableSql() . ' WHERE status IN (?, ?) AND updated_at < ?',
            ['succeeded', 'failed', self::toMicroseconds($before)],
        );
    }

    private function installDueIndex(): void
    {
        $index = $this->table . '_due_idx';
        $exists = match ($this->driver) {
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
        };
        if (!$exists) {
            $this->database->execute(
                'CREATE INDEX ' . self::quoteIdentifier($index, $this->driver) . ' ON '
                . $this->tableSql() . ' (status, next_attempt_at, updated_at)',
            );
        }
    }

    private function tableSql(): string
    {
        return self::quoteIdentifier($this->table, $this->driver);
    }

    private function driverName(): string
    {
        $driver = $this->database->connection()->getAttribute(PDO::ATTR_DRIVER_NAME);

        return is_string($driver) ? $driver : '';
    }

    private static function quoteIdentifier(string $identifier, string $driver): string
    {
        $quote = $driver === 'mysql' ? '`' : '"';

        return $quote . $identifier . $quote;
    }

    private static function mysqlLockName(string $scheduleId): string
    {
        return 'stride_sched_' . substr(hash('sha256', $scheduleId), 0, 48);
    }

    /** @return array{int, int} */
    private static function postgresLockKey(string $scheduleId): array
    {
        $bytes = hex2bin(substr(hash('sha256', $scheduleId), 0, 16));
        if (!is_string($bytes)) {
            throw new RuntimeException('Unable to construct the PostgreSQL scheduler lock key.');
        }
        $parts = unpack('Nfirst/Nsecond', $bytes);
        if (!is_array($parts) || !isset($parts['first'], $parts['second'])) {
            throw new RuntimeException('Unable to decode the PostgreSQL scheduler lock key.');
        }

        return [
            self::toSignedInt32((int) $parts['first']),
            self::toSignedInt32((int) $parts['second']),
        ];
    }

    private static function toSignedInt32(int $value): int
    {
        return $value > 2_147_483_647 ? $value - 4_294_967_296 : $value;
    }

    private static function isTrue(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private static function isFalse(mixed $value): bool
    {
        return $value === false || $value === 0 || $value === '0' || $value === 'f' || $value === 'false';
    }

    private static function runId(string $scheduleId, DateTimeImmutable $scheduledAt): string
    {
        return hash('sha256', $scheduleId . "\0" . $scheduledAt->format('U.u'));
    }

    private static function toMicroseconds(DateTimeImmutable $date): int
    {
        return ((int) $date->format('U') * 1_000_000) + (int) $date->format('u');
    }

    private static function fromMicroseconds(int $value): DateTimeImmutable
    {
        $seconds = intdiv($value, 1_000_000);
        $microseconds = $value % 1_000_000;
        if ($microseconds < 0) {
            $seconds--;
            $microseconds += 1_000_000;
        }
        $utc = DateTimeImmutable::createFromFormat(
            'U.u',
            $seconds . '.' . str_pad((string) $microseconds, 6, '0', STR_PAD_LEFT),
            new DateTimeZone('UTC'),
        );
        if (!$utc instanceof DateTimeImmutable) {
            throw new RuntimeException('Database returned an invalid scheduled timestamp.');
        }

        return $utc;
    }

    private static function truncateUtf8(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }
        $truncated = substr($value, 0, $maxBytes);
        while ($truncated !== '' && (ord($truncated[-1]) & 0xC0) === 0x80) {
            $truncated = substr($truncated, 0, -1);
        }
        if ($truncated !== '' && (ord($truncated[-1]) & 0xC0) === 0xC0) {
            $truncated = substr($truncated, 0, -1);
        }

        return $truncated;
    }

    /** @param array<string, mixed> $row */
    private static function stringColumn(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (!is_string($value)) {
            throw new RuntimeException('Scheduler database returned an invalid ' . $column . ' value.');
        }

        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function intColumn(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?[0-9]+$/', $value) === 1)) {
            throw new RuntimeException('Scheduler database returned an invalid ' . $column . ' value.');
        }

        return (int) $value;
    }
}
