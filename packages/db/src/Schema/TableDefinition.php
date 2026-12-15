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
        $this->add(new ColumnDefinition($name, 'integer'));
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
            if ($column->type === 'integer' && $this->isIdColumn($column)) {
                $parts[] = $dialect->idColumn($column->name);
                continue;
            }
            $parts[] = $column->toSql($dialect);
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
        if ($column->name === 'id' && $column->type === 'integer') {
            $this->idColumn = $column->name;
        }
    }

    private ?string $idColumn = null;

    private function isIdColumn(ColumnDefinition $column): bool
    {
        return $this->idColumn === $column->name;
    }
}
