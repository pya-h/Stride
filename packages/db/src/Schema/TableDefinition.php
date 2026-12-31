<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

/**
 * Collects columns, constraints and indexes for one CREATE TABLE, then
 * renders dialect-specific SQL. Used by hand-written migrations and by the
 * ORM schema generator.
 */
final class TableDefinition
{
    /** @var list<ColumnDefinition> */
    private array $columns = [];

    /** @var list<callable(Dialect): string> constraint clauses rendered at SQL build time */
    private array $constraintBuilders = [];

    /** @var list<array{name: string, columns: list<string>, unique: bool}> */
    private array $indexes = [];

    /** @var array<string, true> */
    private array $columnNames = [];

    /** @var list<string> */
    private array $primaryKeyColumns = [];

    private ?string $idColumn = null;

    public function __construct(private readonly string $table)
    {
        Literal::assertIdentifier($table, 'table');
    }

    public function table(): string
    {
        return $this->table;
    }

    /** @return list<ColumnDefinition> */
    public function columns(): array
    {
        return $this->columns;
    }

    /** @return list<array{name: string, columns: list<string>, unique: bool}> */
    public function indexes(): array
    {
        return $this->indexes;
    }

    public function id(string $name = 'id'): void
    {
        if ($this->idColumn !== null) {
            throw new \InvalidArgumentException('Table definition already has an auto-increment id primary key.');
        }
        if ($this->primaryKeyColumns !== []) {
            throw new \InvalidArgumentException('Table definition already has an explicit primary key.');
        }
        $this->add(new ColumnDefinition($name, 'integer'));
        $this->idColumn = $name;
    }

    /**
     * Explicit primary key for columns that are not database-generated ids
     * (for example string UUIDs or natural keys).
     *
     * @param string|list<string> $columns
     */
    public function primaryKey(string|array $columns): void
    {
        $columns = is_array($columns) ? array_values($columns) : [$columns];
        if ($columns === []) {
            throw new \InvalidArgumentException('Primary key needs at least one column.');
        }
        if ($this->idColumn !== null) {
            throw new \InvalidArgumentException('Table definition already has an auto-increment id primary key.');
        }
        if ($this->primaryKeyColumns !== []) {
            throw new \InvalidArgumentException('Table definition already has an explicit primary key.');
        }
        if (count($columns) !== count(array_unique($columns))) {
            throw new \InvalidArgumentException('Primary key columns must be unique.');
        }
        foreach ($columns as $column) {
            Literal::assertIdentifier($column, 'column');
            if (!isset($this->columnNames[$column])) {
                throw new \InvalidArgumentException('Primary key references unknown column: ' . $column);
            }
        }
        $this->primaryKeyColumns = $columns;
    }

    /** @param array<string, mixed> $options */
    public function string(string $name, int $length = 255, array $options = []): ColumnDefinition
    {
        $options['length'] = $length;

        return $this->addColumn($name, 'string', $options);
    }

    /** @param array<string, mixed> $options */
    public function text(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'text', $options);
    }

    /** @param array<string, mixed> $options */
    public function integer(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'integer', $options);
    }

    /** @param array<string, mixed> $options */
    public function bigint(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'bigint', $options);
    }

    /** @param array<string, mixed> $options */
    public function boolean(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'boolean', $options);
    }

    /** @param array<string, mixed> $options */
    public function float(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'float', $options);
    }

    /** @param array<string, mixed> $options */
    public function decimal(string $name, int $precision = 10, int $scale = 2, array $options = []): ColumnDefinition
    {
        $options['precision'] = $precision;
        $options['scale'] = $scale;

        return $this->addColumn($name, 'decimal', $options);
    }

    /** @param array<string, mixed> $options */
    public function datetime(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'datetime', $options);
    }

    /** @param array<string, mixed> $options */
    public function date(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'date', $options);
    }

    /** @param array<string, mixed> $options */
    public function json(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'json', $options);
    }

    /** @param array<string, mixed> $options */
    public function binary(string $name, array $options = []): ColumnDefinition
    {
        return $this->addColumn($name, 'binary', $options);
    }

    /**
     * Integer column referencing another table's primary key, with a
     * FOREIGN KEY constraint.
     *
     * @param array<string, mixed> $options column options (nullable, ...)
     */
    public function foreignId(string $name, string $referencesTable, string $referencesColumn = 'id', array $options = []): ColumnDefinition
    {
        Literal::assertIdentifier($referencesTable, 'table');
        Literal::assertIdentifier($referencesColumn, 'column');
        $column = $this->integer($name, $options);
        $this->constraintBuilders[] = static fn (Dialect $dialect): string => 'FOREIGN KEY ('
            . $dialect->quoteIdentifier($name) . ') REFERENCES '
            . $dialect->quoteIdentifier($referencesTable) . ' (' . $dialect->quoteIdentifier($referencesColumn) . ')';

        return $column;
    }

    /**
     * FOREIGN KEY constraint for an already-declared column.
     */
    public function foreign(string $column, string $referencesTable, string $referencesColumn = 'id'): void
    {
        Literal::assertIdentifier($column, 'column');
        Literal::assertIdentifier($referencesTable, 'table');
        Literal::assertIdentifier($referencesColumn, 'column');
        $this->constraintBuilders[] = static fn (Dialect $dialect): string => 'FOREIGN KEY ('
            . $dialect->quoteIdentifier($column) . ') REFERENCES '
            . $dialect->quoteIdentifier($referencesTable) . ' (' . $dialect->quoteIdentifier($referencesColumn) . ')';
    }

    /** @param list<string> $columns */
    public function unique(array $columns, ?string $name = null): void
    {
        $indexName = $name ?? $this->table . '_' . implode('_', $columns) . '_unique';
        Literal::assertIdentifier($indexName, 'index');
        foreach ($columns as $column) {
            Literal::assertIdentifier($column, 'column');
        }
        $this->indexes[] = ['name' => $indexName, 'columns' => array_values($columns), 'unique' => true];
    }

    /** @param list<string> $columns */
    public function index(array $columns, ?string $name = null): void
    {
        $indexName = $name ?? $this->table . '_' . implode('_', $columns) . '_index';
        Literal::assertIdentifier($indexName, 'index');
        foreach ($columns as $column) {
            Literal::assertIdentifier($column, 'column');
        }
        $this->indexes[] = ['name' => $indexName, 'columns' => array_values($columns), 'unique' => false];
    }

    public function toSql(Dialect $dialect, bool $ifNotExists = false): string
    {
        $parts = [];
        foreach ($this->columns as $column) {
            if ($this->idColumn !== null && $column->name === $this->idColumn) {
                $parts[] = $dialect->idColumn($column->name);
                continue;
            }
            $parts[] = $column->toSql($dialect);
        }
        if ($this->primaryKeyColumns !== []) {
            $columns = array_map(
                static fn (string $column): string => $dialect->quoteIdentifier($column),
                $this->primaryKeyColumns,
            );
            $parts[] = 'PRIMARY KEY (' . implode(', ', $columns) . ')';
        }
        foreach ($this->constraintBuilders as $build) {
            $parts[] = $build($dialect);
        }

        return 'CREATE TABLE ' . ($ifNotExists ? 'IF NOT EXISTS ' : '')
            . $dialect->quoteIdentifier($this->table)
            . ' (' . implode(', ', $parts) . ')';
    }

    /** @param array<string, mixed> $options */
    private function addColumn(string $name, string $type, array $options): ColumnDefinition
    {
        $column = new ColumnDefinition($name, $type, $options);
        $this->add($column);

        return $column;
    }

    private function add(ColumnDefinition $column): void
    {
        if (isset($this->columnNames[$column->name])) {
            throw new \InvalidArgumentException('Duplicate column in table definition: ' . $column->name);
        }
        $this->columnNames[$column->name] = true;
        $this->columns[] = $column;
    }
}
