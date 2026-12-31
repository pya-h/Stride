<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

use Stride\Db\Database;

final class SqliteSchemaInspector implements SchemaInspector
{
    /** @return array<string, array<string, string>> */
    public function inspect(Database $db): array
    {
        $tables = $db->fetchAll(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        );
        $schema = [];
        foreach ($tables as $row) {
            $table = (string) ($row['name'] ?? '');
            if ($table === '') {
                continue;
            }
            $quoted = '"' . str_replace('"', '""', $table) . '"';
            $columns = [];
            foreach ($db->fetchAll('PRAGMA table_info(' . $quoted . ')') as $column) {
                $name = (string) ($column['name'] ?? '');
                if ($name !== '') {
                    $columns[$name] = (string) ($column['type'] ?? '');
                }
            }
            $schema[$table] = $columns;
        }

        return $schema;
    }
}
