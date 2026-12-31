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
        $rows = $db->fetchAll(
            'SELECT t.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name, c.COLUMN_TYPE AS column_type'
            . ' FROM INFORMATION_SCHEMA.TABLES t'
            . ' LEFT JOIN INFORMATION_SCHEMA.COLUMNS c'
            . ' ON c.TABLE_SCHEMA = t.TABLE_SCHEMA AND c.TABLE_NAME = t.TABLE_NAME'
            . " WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE'"
            . ' ORDER BY t.TABLE_NAME, c.ORDINAL_POSITION',
        );
        foreach ($rows as $row) {
            $table = (string) ($row['table_name'] ?? '');
            if ($table === '') {
                continue;
            }
            $schema[$table] ??= [];
            $column = (string) ($row['column_name'] ?? '');
            if ($column !== '') {
                $schema[$table][$column] = (string) ($row['column_type'] ?? '');
            }
        }

        return $schema;
    }
}
