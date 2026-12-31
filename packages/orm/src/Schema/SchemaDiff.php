<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

/**
 * Computes the schema change operations needed to bring a live database in
 * line with entity metadata. Deliberately conservative (v1):
 *
 *  - missing table          -> createTable operation (+ dropTable down)
 *  - missing column         -> addColumn operation (+ dropColumn down)
 *  - type-family mismatch   -> unsupported (needs a hand-written migration)
 *  - extra tables/columns   -> warnings only, never dropped automatically
 */
final class SchemaDiff
{
    /**
     * @param array<string, array<string, mixed>> $metadataByEntity
     * @param array<string, array<string, string>> $inspected table => column => declared type
     * @return array{operations: list<array<string, mixed>>, warnings: list<string>, unsupported: list<string>}
     */
    public static function diff(array $metadataByEntity, array $inspected, string $dialectName): array
    {
        $operations = [];
        $warnings = [];
        $unsupported = [];
        $knownTables = [];

        $creates = [];
        foreach ($metadataByEntity as $metadata) {
            $table = (string) $metadata['table'];
            $knownTables[$table] = true;
            $expected = self::expectedColumns($metadata, $metadataByEntity);

            if (!isset($inspected[$table])) {
                $creates[] = ['op' => 'createTable', 'metadata' => $metadata];
                continue;
            }

            $existing = $inspected[$table];
            foreach ($expected as $columnName => $column) {
                if (!array_key_exists($columnName, $existing)) {
                    if (($column['isId'] ?? false) === true) {
                        $unsupported[] = "Table {$table} exists without its primary-key column {$columnName}; add it with a hand-written migration.";
                    } else {
                        $operations[] = ['op' => 'addColumn', 'table' => $table, 'column' => $column];
                    }
                    continue;
                }
                $declared = (string) $existing[$columnName];
                if (self::familyMismatch($column['type'], $declared, $dialectName)) {
                    $unsupported[] = "Column {$table}.{$columnName} has type {$declared}, entity expects {$column['type']}; altering column types needs a hand-written migration.";
                }
            }
            foreach (array_keys($existing) as $existingColumn) {
                if (!isset($expected[$existingColumn])) {
                    $warnings[] = "Database column {$table}.{$existingColumn} is not in the entity metadata (left untouched).";
                }
            }
        }

        foreach (self::orderCreates($creates, $metadataByEntity) as $create) {
            $operations[] = $create;
        }

        foreach (array_keys($inspected) as $table) {
            if ($table === 'stride_migrations') {
                continue;
            }
            if (!isset($knownTables[$table])) {
                $warnings[] = "Database table {$table} has no matching entity (left untouched).";
            }
        }

        return ['operations' => $operations, 'warnings' => $warnings, 'unsupported' => $unsupported];
    }

    /**
     * Expected columns keyed by column name.
     *
     * @param array<string, mixed> $metadata
     * @param array<string, array<string, mixed>> $metadataByEntity
     * @return array<string, array<string, mixed>>
     */
    private static function expectedColumns(array $metadata, array $metadataByEntity): array
    {
        $expected = [];
        foreach (($metadata['columns'] ?? []) as $column) {
            $expected[(string) $column['column']] = [
                'column' => (string) $column['column'],
                'type' => (string) $column['type'],
                'nullable' => (bool) ($column['nullable'] ?? false),
                'unique' => (bool) ($column['unique'] ?? false),
                'hasDefault' => (bool) ($column['hasDefault'] ?? false),
                'default' => $column['default'] ?? null,
                'length' => $column['length'] ?? null,
                'precision' => $column['precision'] ?? null,
                'scale' => $column['scale'] ?? null,
                'isId' => (string) ($metadata['id'] ?? '') === (string) ($column['property'] ?? ''),
                'property' => (string) ($column['property'] ?? ''),
            ];
        }
        foreach (($metadata['relations'] ?? []) as $relation) {
            if (($relation['kind'] ?? null) !== 'manyToOne') {
                continue;
            }
            $fk = (string) ($relation['column'] ?? '');
            if ($fk !== '' && !isset($expected[$fk])) {
                $targetMeta = $metadataByEntity[(string) ($relation['target'] ?? '')] ?? null;
                $targetId = is_array($targetMeta) ? ($targetMeta['columns'][(string) ($targetMeta['id'] ?? '')] ?? null) : null;
                $expected[$fk] = [
                    'column' => $fk,
                    'type' => is_array($targetId) ? (string) ($targetId['type'] ?? 'integer') : 'integer',
                    'nullable' => (bool) ($relation['nullable'] ?? false),
                    'unique' => false,
                    'hasDefault' => false,
                    'default' => null,
                    'length' => is_array($targetId) ? ($targetId['length'] ?? null) : null,
                    'precision' => is_array($targetId) ? ($targetId['precision'] ?? null) : null,
                    'scale' => is_array($targetId) ? ($targetId['scale'] ?? null) : null,
                    'isId' => false,
                    'property' => '',
                ];
            }
        }

        return $expected;
    }

    /**
     * Order create-table operations so referenced tables come first.
     *
     * @param list<array<string, mixed>> $creates
     * @param array<string, array<string, mixed>> $metadataByEntity
     * @return list<array<string, mixed>>
     */
    private static function orderCreates(array $creates, array $metadataByEntity): array
    {
        $byTable = [];
        foreach ($creates as $create) {
            $byTable[(string) $create['metadata']['table']] = $create;
        }
        $ordered = [];
        $visited = [];

        $visit = static function (string $table) use (&$visit, &$ordered, &$visited, $byTable, $metadataByEntity): void {
            if (isset($visited[$table]) || !isset($byTable[$table])) {
                return;
            }
            $visited[$table] = true;
            $metadata = $byTable[$table]['metadata'];
            foreach (($metadata['relations'] ?? []) as $relation) {
                if (($relation['kind'] ?? null) === 'manyToOne') {
                    $target = $metadataByEntity[(string) $relation['target']] ?? null;
                    if (is_array($target)) {
                        $visit((string) $target['table']);
                    }
                }
            }
            $ordered[] = $byTable[$table];
        };

        foreach (array_keys($byTable) as $table) {
            $visit($table);
        }

        return $ordered;
    }

    private static function familyMismatch(string $expectedLogical, string $declared, string $dialectName): bool
    {
        if ($dialectName === 'sqlite') {
            // SQLite declared types are affinity names chosen by our own DDL
            // (boolean/datetime/json are INTEGER/TEXT), so a family check
            // would false-positive. Presence-only diffing on SQLite.
            return false;
        }
        $expected = self::logicalFamily($expectedLogical);
        $actual = self::declaredFamily($declared);

        return $expected !== $actual;
    }

    private static function logicalFamily(string $logical): string
    {
        return match ($logical) {
            'integer', 'bigint' => 'integer',
            'string', 'text' => 'string',
            'boolean' => 'boolean',
            'float' => 'float',
            'decimal' => 'decimal',
            'datetime' => 'datetime',
            'date' => 'date',
            'json' => 'json',
            'binary' => 'binary',
            default => $logical,
        };
    }

    private static function declaredFamily(string $declared): string
    {
        $type = strtoupper(trim($declared));
        if (str_contains($type, 'TINYINT(1)')) {
            return 'boolean';
        }
        if (str_contains($type, 'BOOL')) {
            return 'boolean';
        }
        if (str_contains($type, 'JSON')) {
            return 'json';
        }
        if (str_contains($type, 'TIMESTAMP') || str_contains($type, 'DATETIME')) {
            return 'datetime';
        }
        if ($type === 'DATE' || str_starts_with($type, 'DATE')) {
            return 'date';
        }
        if (str_contains($type, 'DECIMAL') || str_contains($type, 'NUMERIC')) {
            return 'decimal';
        }
        if (str_contains($type, 'DOUBLE') || str_contains($type, 'FLOAT') || str_contains($type, 'REAL')) {
            return 'float';
        }
        if (str_contains($type, 'INT')) {
            return 'integer';
        }
        if (str_contains($type, 'CHAR') || str_contains($type, 'TEXT') || str_contains($type, 'CLOB')) {
            return 'string';
        }
        if (str_contains($type, 'BLOB') || str_contains($type, 'BYTEA')) {
            return 'binary';
        }

        return strtolower($type);
    }
}
