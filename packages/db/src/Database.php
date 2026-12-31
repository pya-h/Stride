<?php

declare(strict_types=1);

namespace Stride\Db;

/**
 * Minimal, explicit database interface. No ORM, no query builder.
 *
 * Implementations are normal DI services; apps that never reference this
 * interface never load database code.
 */
interface Database
{
    /**
     * Fetch the first row or null.
     *
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array;

    /**
     * Fetch all rows.
     *
     * @param array<int|string, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * Execute a statement and return the number of affected rows.
     *
     * @param array<int|string, mixed> $params
     */
    public function execute(string $sql, array $params = []): int;

    /**
     * Execute an insert statement and return the last insert id.
     *
     * @param array<int|string, mixed> $params
     */
    public function insert(string $sql, array $params = []): string;

    /**
     * Run work inside a transaction. Commits on success, rolls back on
     * Throwable, then rethrows.
     *
     * @template T
     * @param callable(self): T $work
     * @return T
     */
    public function transaction(callable $work): mixed;

    /**
     * Normalized PDO driver name (for example "sqlite", "mysql", "pgsql")
     * without forcing a lazy connection when derivable from configuration.
     */
    public function driverName(): string;

    /**
     * The underlying PDO connection (lazy-connect). Escape hatch.
     */
    public function connection(): \PDO;
}
