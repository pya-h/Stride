<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

/**
 * One column in a table definition. Mutable fluent builder used inside
 * SchemaBuilder::createTable() callbacks and ORM-generated migrations.
 */
final class ColumnDefinition
{
    public bool $nullable = false;
    public bool $unique = false;
    public bool $hasDefault = false;
    public mixed $default = null;

    /** @var array<string, mixed> */
    public array $options = [];

    /**
     * @param array<string, mixed> $options length, precision, scale, nullable, unique, default
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        array $options = [],
    ) {
        Literal::assertIdentifier($name, 'column');
        $this->options = $options;
        if (($options['nullable'] ?? false) === true) {
            $this->nullable = true;
        }
        if (($options['unique'] ?? false) === true) {
            $this->unique = true;
        }
        if (array_key_exists('default', $options)) {
            $this->hasDefault = true;
            $this->default = $options['default'];
        }
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function unique(bool $unique = true): self
    {
        $this->unique = $unique;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }

    public function toSql(Dialect $dialect): string
    {
        $sql = $dialect->quoteIdentifier($this->name) . ' ' . $dialect->columnType($this->type, $this->options);
        if (!$this->nullable) {
            $sql .= ' NOT NULL';
        }
        if ($this->unique) {
            $sql .= ' UNIQUE';
        }
        if ($this->hasDefault) {
            $rendered = $dialect->literal($this->default);
            // mysql 8.0+ requires expression syntax DEFAULT (...) for TEXT/BLOB/JSON defaults
            if ($dialect->name() === 'mysql' && $this->default !== null && in_array($this->type, ['text', 'json', 'binary'], true)) {
                $rendered = '(' . $rendered . ')';
            }
            $sql .= ' DEFAULT ' . $rendered;
        }

        return $sql;
    }
}
