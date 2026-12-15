<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

final class PgsqlDialect implements Dialect
{
    public function name(): string
    {
        return 'pgsql';
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function idColumn(string $name): string
    {
        return $this->quoteIdentifier($name) . ' INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY';
    }

    public function columnType(string $logical, array $options = []): string
    {
        return match ($logical) {
            'integer' => 'INTEGER',
            'bigint' => 'BIGINT',
            'string' => 'VARCHAR(' . self::length($options) . ')',
            'text' => 'TEXT',
            'boolean' => 'BOOLEAN',
            'float' => 'DOUBLE PRECISION',
            'decimal' => 'DECIMAL(' . self::precision($options) . ',' . self::scale($options) . ')',
            'datetime' => 'TIMESTAMP',
            'date' => 'DATE',
            'json' => 'JSONB',
            'binary' => 'BYTEA',
            default => throw new \InvalidArgumentException('Unknown column type: ' . $logical),
        };
    }

    public function literal(mixed $value): string
    {
        return Literal::render($value, true);
    }

    /** @param array<string, mixed> $options */
    private static function length(array $options): int
    {
        $length = $options['length'] ?? 255;

        return is_int($length) && $length > 0 ? $length : 255;
    }

    /** @param array<string, mixed> $options */
    private static function precision(array $options): int
    {
        $precision = $options['precision'] ?? 10;

        return is_int($precision) && $precision > 0 ? $precision : 10;
    }

    /** @param array<string, mixed> $options */
    private static function scale(array $options): int
    {
        $scale = $options['scale'] ?? 2;

        return is_int($scale) && $scale >= 0 ? $scale : 2;
    }
}
