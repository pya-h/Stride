<?php

declare(strict_types=1);

namespace Stride\Db;

use Stride\Events\Outbox\OutboxMessage;
use Stride\Events\Outbox\OutboxStore;
use Throwable;

final class PdoOutboxStore implements OutboxStore
{
    private bool $schemaReady = false;

    public function __construct(private readonly Database $database) {}

    public function add(OutboxMessage $message): string
    {
        $this->ensureSchema();
        $id = $message->id ?? bin2hex(random_bytes(16));
        $this->database->execute(
            'INSERT INTO stride_outbox '
            . '(id, event_class, payload, headers, created_at, available_at, attempts) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $id,
                $message->eventClass,
                $message->payload,
                json_encode($message->headers, JSON_THROW_ON_ERROR),
                $message->createdAt,
                $message->availableAt,
                $message->attempts,
            ],
        );

        return $id;
    }

    public function claim(string $owner, int $limit, int $leaseSeconds): array
    {
        if ($owner === '') {
            throw new \InvalidArgumentException('Outbox owner cannot be empty.');
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException('Outbox batch limit must be at least 1.');
        }
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('Outbox lease seconds must be at least 1.');
        }

        $this->ensureSchema();
        $limit = max(1, $limit);
        $now = time();
        $leaseUntil = $now + max(1, $leaseSeconds);
        $rows = $this->database->fetchAll(
            'SELECT id FROM stride_outbox '
            . 'WHERE processed_at IS NULL AND failed_at IS NULL '
            . 'AND available_at <= ? AND (lease_until IS NULL OR lease_until <= ?) '
            . 'ORDER BY created_at, id LIMIT ?',
            [$now, $now, $limit],
        );

        $claimedIds = [];
        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $updated = $this->database->execute(
                'UPDATE stride_outbox SET lease_owner = ?, lease_until = ? '
                . 'WHERE id = ? AND processed_at IS NULL AND failed_at IS NULL '
                . 'AND available_at <= ? AND (lease_until IS NULL OR lease_until <= ?)',
                [$owner, $leaseUntil, $id, $now, $now],
            );
            if ($updated !== 1) {
                continue;
            }
            $claimedIds[] = $id;
            if (count($claimedIds) >= $limit) {
                break;
            }
        }

        if ($claimedIds === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($claimedIds), '?'));
        $storedRows = $this->database->fetchAll(
            'SELECT id, event_class, payload, headers, created_at, available_at, attempts '
            . 'FROM stride_outbox WHERE id IN (' . $placeholders . ')',
            $claimedIds,
        );
        $byId = [];
        foreach ($storedRows as $stored) {
            $byId[(string) ($stored['id'] ?? '')] = $stored;
        }

        $claimed = [];
        foreach ($claimedIds as $id) {
            if (isset($byId[$id])) {
                $claimed[] = $this->messageFromRow($byId[$id]);
            }
        }

        return $claimed;
    }

    public function acknowledge(string $id): void
    {
        $this->ensureSchema();
        $this->database->execute(
            'UPDATE stride_outbox SET processed_at = ?, lease_owner = NULL, lease_until = NULL '
            . 'WHERE id = ?',
            [time(), $id],
        );
    }

    public function retry(string $id, int $attempts, int $availableAt, string $error): void
    {
        $this->ensureSchema();
        $this->database->execute(
            'UPDATE stride_outbox SET attempts = ?, available_at = ?, lease_owner = NULL, '
            . 'lease_until = NULL, last_error = ? WHERE id = ?',
            [$attempts, $availableAt, $error, $id],
        );
    }

    public function fail(string $id, int $attempts, string $error): void
    {
        $this->ensureSchema();
        $this->database->execute(
            'UPDATE stride_outbox SET attempts = ?, failed_at = ?, lease_owner = NULL, '
            . 'lease_until = NULL, last_error = ? WHERE id = ?',
            [$attempts, time(), $error, $id],
        );
    }

    /** @param array<string, mixed> $row */
    private function messageFromRow(array $row): OutboxMessage
    {
        $eventClass = (string) ($row['event_class'] ?? '');
        if (!class_exists($eventClass)) {
            throw new \RuntimeException('Outbox event class does not exist: ' . $eventClass);
        }

        $headers = json_decode((string) ($row['headers'] ?? '{}'), true);
        if (!is_array($headers)) {
            $headers = [];
        }

        /** @var array<string, string> */
        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $normalizedHeaders[$name] = $value;
            }
        }

        return new OutboxMessage(
            eventClass: $eventClass,
            payload: (string) ($row['payload'] ?? ''),
            headers: $normalizedHeaders,
            createdAt: (int) ($row['created_at'] ?? 0),
            availableAt: (int) ($row['available_at'] ?? 0),
            attempts: (int) ($row['attempts'] ?? 0),
            id: (string) ($row['id'] ?? ''),
        );
    }

    private function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }

        try {
            $this->database->execute(
                'CREATE TABLE IF NOT EXISTS stride_outbox ('
                . 'id VARCHAR(64) PRIMARY KEY, '
                . 'event_class VARCHAR(255) NOT NULL, '
                . 'payload TEXT NOT NULL, '
                . 'headers TEXT NOT NULL, '
                . 'created_at BIGINT NOT NULL, '
                . 'available_at BIGINT NOT NULL, '
                . 'attempts INTEGER NOT NULL DEFAULT 0, '
                . 'lease_owner VARCHAR(64), '
                . 'lease_until BIGINT, '
                . 'processed_at BIGINT, '
                . 'failed_at BIGINT, '
                . 'last_error TEXT'
                . ')',
            );
            $this->ensureIndex();
        } catch (Throwable $error) {
            throw new \RuntimeException('Cannot initialize the event outbox schema.', previous: $error);
        }

        $this->schemaReady = true;
    }

    private function ensureIndex(): void
    {
        $driver = $this->database->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $driver = is_string($driver) ? $driver : '';
        $index = 'stride_outbox_claim_idx';
        $exists = match ($driver) {
            'sqlite' => $this->database->fetchOne(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND name = ? AND tbl_name = 'stride_outbox'",
                [$index],
            ) !== null,
            'pgsql' => ((int) (($this->database->fetchOne(
                "SELECT COUNT(*) AS count FROM pg_indexes WHERE schemaname = current_schema() AND tablename = 'stride_outbox' AND indexname = ?",
                [$index],
            ))['count'] ?? 0)) > 0,
            'mysql' => ((int) (($this->database->fetchOne(
                'SELECT COUNT(*) AS count FROM information_schema.statistics'
                . " WHERE table_schema = DATABASE() AND table_name = 'stride_outbox' AND index_name = ?",
                [$index],
            ))['count'] ?? 0)) > 0,
            default => false,
        };
        if (!$exists) {
            $this->database->execute(
                'CREATE INDEX stride_outbox_claim_idx '
                . 'ON stride_outbox (processed_at, failed_at, available_at, lease_until, created_at)',
            );
        }
    }
}
