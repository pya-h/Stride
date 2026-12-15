<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

/**
 * SQL dialect differences for schema generation. Implementations are pure
 * string builders (no live connection needed), which keeps migration DDL
 * testable for every dialect from any machine.
 */
interface Dialect
{
    /** @return string 'sqlite'|'mysql'|'pgsql' */
    public function name(): string;

    public function quoteIdentifier(string $identifier): string;

    /** Full column definition for an auto-incrementing primary key. */
    public function idColumn(string $name): string;

    /**
     * Physical type for a logical column type.
     *
     * @param array<string, mixed> $options length, precision, scale
     */
    public function columnType(string $logical, array $options = []): string;

    /** SQL literal for a DEFAULT clause value. */
    public function literal(mixed $value): string;
}
