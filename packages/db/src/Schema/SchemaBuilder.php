<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

use Stride\Db\Database;
use Stride\Db\DatabaseException;

/**
 * Executes portable DDL through a Database connection. This is the write
 * API for hand-written (and ORM-generated) migrations: migrations stay the
 * same across SQLite/MySQL/PostgreSQL while the builder renders dialect
 * SQL. Raw SQL is still available any time via Database::execute().
 */
final class SchemaBuilder
{
    public function __construct(
        private readonly Database $db,
        private readonly Dialect $dialect,
    ) {}

    public static function forDatabase(Database $db): self
    {
        $driver = (string) $db->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return new self($db, self::dialectForDriver($driver));
    }

    public static function dialectForDriver(string $driver): Dialect
    {
        return match ($driver) {
            'sqlite' => new SqliteDialect(),
            'mysql' => new MysqlDialect(),
            'pgsql' => new PgsqlDialect(),
            default => throw new DatabaseException(
                'Unsupported database driver for schema generation: ' . ($driver === '' ? '(unknown)' : $driver)
                . ' (supported: sqlite, mysql, pgsql)',
            ),
        };
    }

    public function dialect(): Dialect
    {
        return $this->dialect;
    }

    public function database(): Database
    {
        return $this->db;
    }

    /**
     * @param callable(TableDefinition): void $define
     */
    public function createTable(string $table, callable $define, bool $ifNotExists = false): void
    {
        Literal::assertIdentifier($table, 'table');
        $definition = new TableDefinition($table);
        $define($definition);
        $this->db->execute($definition->toSql($this->dialect, $ifNotExists));
        foreach ($definition->indexes() as $index) {
            $this->executeIndex($table, $index, $ifNotExists);
        }
    }

    public function dropTable(string $table, bool $ifExists = true): void
    {
        Literal::assertIdentifier($table, 'table');
        $this->db->execute(
            'DROP TABLE ' . ($ifExists ? 'IF EXISTS ' : '') . $this->dialect->quoteIdentifier($table),
        );
    }

    /**
     * @param array<string, mixed> $options length, precision, scale, nullable, unique, default
     */
    public function addColumn(string $table, string $name, string $type, array $options = []): void
    {
        Literal::assertIdentifier($table, 'table');
        $column = new ColumnDefinition($name, $type, $options);
        $this->db->execute(
            'ALTER TABLE ' . $this->dialect->quoteIdentifier($table) . ' ADD COLUMN ' . $column->toSql($this->dialect),
        );
    }

    public function dropColumn(string $table, string $name): void
    {
        Literal::assertIdentifier($table, 'table');
        Literal::assertIdentifier($name, 'column');
        $this->db->execute(
            'ALTER TABLE ' . $this->dialect->quoteIdentifier($table)
            . ' DROP COLUMN ' . $this->dialect->quoteIdentifier($name),
        );
    }

    public function renameColumn(string $table, string $from, string $to): void
    {
        Literal::assertIdentifier($table, 'table');
        Literal::assertIdentifier($from, 'column');
        Literal::assertIdentifier($to, 'column');
        $this->db->execute(
            'ALTER TABLE ' . $this->dialect->quoteIdentifier($table)
            . ' RENAME COLUMN ' . $this->dialect->quoteIdentifier($from)
            . ' TO ' . $this->dialect->quoteIdentifier($to),
        );
    }

    public function renameTable(string $from, string $to): void
    {
        Literal::assertIdentifier($from, 'table');
        Literal::assertIdentifier($to, 'table');
        $this->db->execute(
            'ALTER TABLE ' . $this->dialect->quoteIdentifier($from)
            . ' RENAME TO ' . $this->dialect->quoteIdentifier($to),
        );
    }

    /** @param list<string> $columns */
    public function createIndex(string $name, string $table, array $columns, bool $unique = false): void
    {
        Literal::assertIdentifier($name, 'index');
        Literal::assertIdentifier($table, 'table');
        $this->executeIndex($table, ['name' => $name, 'columns' => array_values($columns), 'unique' => $unique]);
    }

    public function dropIndex(string $name, ?string $table = null): void
    {
        Literal::assertIdentifier($name, 'index');
        $sql = 'DROP INDEX ' . $this->dialect->quoteIdentifier($name);
        if ($this->dialect->name() === 'mysql') {
            if ($table === null) {
                throw new \InvalidArgumentException('MySQL DROP INDEX requires the table name.');
            }
            Literal::assertIdentifier($table, 'table');
            $sql .= ' ON ' . $this->dialect->quoteIdentifier($table);
        }
        $this->db->execute($sql);
    }

    /** @param array{name: string, columns: list<string>, unique: bool} $index */
    private function executeIndex(string $table, array $index, bool $ifNotExists = false): void
    {
        if ($ifNotExists && $this->indexExists($table, $index['name'])) {
            return;
        }
        $columns = [];
        foreach ($index['columns'] as $column) {
            Literal::assertIdentifier($column, 'column');
            $columns[] = $this->dialect->quoteIdentifier($column);
        }
        $this->db->execute(
            'CREATE ' . ($index['unique'] ? 'UNIQUE ' : '') . 'INDEX '
            . $this->dialect->quoteIdentifier($index['name'])
            . ' ON ' . $this->dialect->quoteIdentifier($table)
            . ' (' . implode(', ', $columns) . ')',
        );
    }

    private function indexExists(string $table, string $name): bool
    {
        return match ($this->dialect->name()) {
            'sqlite' => $this->db->fetchOne(
                "SELECT name FROM sqlite_master WHERE type = 'index' AND name = ? AND tbl_name = ?",
                [$name, $table],
            ) !== null,
            'pgsql' => ((int) (($this->db->fetchOne(
                'SELECT COUNT(*) AS count FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
                [$table, $name],
            ))['count'] ?? 0)) > 0,
            'mysql' => ((int) (($this->db->fetchOne(
                'SELECT COUNT(*) AS count FROM information_schema.statistics'
                . ' WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?',
                [$table, $name],
            ))['count'] ?? 0)) > 0,
            default => false,
        };
    }
}
