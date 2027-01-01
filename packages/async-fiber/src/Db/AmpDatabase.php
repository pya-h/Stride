<?php

declare(strict_types=1);

namespace Stride\AsyncFiber\Db;

use Amp\Mysql\MysqlResult;
use Amp\Sql\SqlLink;
use Amp\Sql\SqlResult;
use Amp\Sql\SqlTransaction;
use Stride\Async\Context;
use Stride\Db\Database;
use Stride\Db\DatabaseException;
use Stride\Db\QueryException;
use Throwable;

final class AmpDatabase implements Database
{
    private readonly string $transactionContextKey;

    /**
     * @param SqlLink<*, *, *> $pool
     */
    public function __construct(
        private readonly SqlLink $pool,
        private readonly string $driver,
    ) {
        $this->transactionContextKey = 'fiber_sql_transaction_' . spl_object_id($this);
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $result = $this->run($sql, $params);
        try {
            return $result->fetchRow();
        } finally {
            self::drain($result);
        }
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $result = $this->run($sql, $params);
        $rows = [];
        while (($row = $result->fetchRow()) !== null) {
            $rows[] = $row;
        }

        return $rows;
    }

    public function execute(string $sql, array $params = []): int
    {
        $result = $this->run($sql, $params);
        $affected = $result->getRowCount();
        $returned = 0;
        while ($result->fetchRow() !== null) {
            $returned++;
        }

        return $affected ?? $returned;
    }

    public function insert(string $sql, array $params = []): string
    {
        if ($this->driver === 'pgsql') {
            if (Context::getLocal($this->transactionContextKey) instanceof SqlTransaction) {
                self::drain($this->run($sql, $params));
                return $this->postgresLastInsertId($sql);
            }

            return $this->transaction(function () use ($sql, $params): string {
                self::drain($this->run($sql, $params));

                return $this->postgresLastInsertId($sql);
            });
        }

        $result = $this->run($sql, $params);
        try {
            if (!$result instanceof MysqlResult || ($id = $result->getLastInsertId()) === null) {
                throw new DatabaseException('Database did not return a last insert id.');
            }

            return (string) $id;
        } finally {
            self::drain($result);
        }
    }

    public function transaction(callable $work): mixed
    {
        if (Context::getLocal($this->transactionContextKey) instanceof SqlTransaction) {
            throw new DatabaseException('Nested transactions are not supported by the Fiber database adapter.');
        }

        try {
            $transaction = $this->pool->beginTransaction();
        } catch (Throwable $error) {
            throw new QueryException('Transaction failed to start: ' . $error->getMessage(), '<transaction>', [], $error);
        }

        Context::setLocal($this->transactionContextKey, $transaction);
        try {
            $result = $work($this);
            if ($transaction->isActive()) {
                $transaction->commit();
            }

            return $result;
        } catch (Throwable $error) {
            if ($transaction->isActive()) {
                try {
                    $transaction->rollback();
                } catch (Throwable $rollbackError) {
                    throw new DatabaseException(
                        'Transaction failed (' . $error->getMessage() . ') and rollback failed: ' . $rollbackError->getMessage(),
                        0,
                        $rollbackError,
                    );
                }
            }
            throw $error;
        } finally {
            Context::forgetLocal($this->transactionContextKey);
        }
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    public function connection(): \PDO
    {
        throw new DatabaseException(
            'Raw connection() is not supported by the Fiber database adapter because it uses a wire-protocol connection pool.',
        );
    }

    private function postgresLastInsertId(string $sql): string
    {
        $row = $this->fetchOne('SELECT LASTVAL() AS id');
        $id = $row['id'] ?? null;
        if (is_int($id) || is_string($id)) {
            return (string) $id;
        }

        throw new DatabaseException('Database did not return a last insert id for query: ' . $sql);
    }

    /**
     * @param array<int|string, mixed> $params
     * @return SqlResult<*>
     */
    private function run(string $sql, array $params): SqlResult
    {
        try {
            [$query, $values] = SqlParameters::compile($sql, $params, $this->driver);
            $transaction = Context::getLocal($this->transactionContextKey);
            $executor = $transaction instanceof SqlTransaction ? $transaction : $this->pool;

            return $executor->execute($query, $values);
        } catch (QueryException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new QueryException('Database query failed: ' . $error->getMessage(), $sql, $params, $error);
        }
    }

    /** @param SqlResult<*> $result */
    private static function drain(SqlResult $result): void
    {
        while ($result->fetchRow() !== null) {
        }
    }
}
