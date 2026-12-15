<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

final class SqliteDialect implements Dialect
{
    public function name(): string
    {
        return 'sqlite';
    }

    public function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    public function idColumn(string $name): string
    {
        return $this->quoteIdentifier($name) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
    }

    public function columnType(string $logical, array $options = []): string
    {
        return match ($logical) {
            'integer', 'bigint', 'boolean' => 'INTEGER',
            'string' => 'VARCHAR(' . self::length($options) . ')',
            'text', 'datetime', 'date', 'json' => 'TEXT',
            'float' => 'REAL',
            'decimal' => 'NUMERIC(' . self::precision($options) . ',' . self::scale($options) . ')',
            'binary' => 'BLOB',
            default => throw new \InvalidArgumentException('Unknown column type: ' . $logical),
        };
    }

    public function literal(mixed $value): string
    {
        return Literal::render($value, false);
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
