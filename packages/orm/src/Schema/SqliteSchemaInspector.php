<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

use Stride\Db\Database;
use Stride\Orm\OrmException;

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
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
                throw new OrmException('Refusing to introspect unexpected table name: ' . $table);
            }
            $columns = [];
            foreach ($db->fetchAll('PRAGMA table_info("' . $table . '")') as $column) {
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
