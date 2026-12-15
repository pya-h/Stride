<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

use Stride\Db\Database;

final class MysqlSchemaInspector implements SchemaInspector
{
    /** @return array<string, array<string, string>> */
    public function inspect(Database $db): array
    {
        $schema = [];
        foreach ($db->fetchAll("SELECT TABLE_NAME AS name FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME") as $row) {
            $table = (string) ($row['name'] ?? '');
            if ($table === '') {
                continue;
            }
            $columns = [];
            foreach ($db->fetchAll('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]) as $column) {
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
