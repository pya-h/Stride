<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

use Stride\Db\Database;

final class PgsqlSchemaInspector implements SchemaInspector
{
    /** @return array<string, array<string, string>> */
    public function inspect(Database $db): array
    {
        $schema = [];
        $rows = $db->fetchAll(
            'SELECT t.table_name AS table_name, c.column_name AS column_name, c.data_type AS column_type'
            . ' FROM information_schema.tables t'
            . ' LEFT JOIN information_schema.columns c'
            . ' ON c.table_schema = t.table_schema AND c.table_name = t.table_name'
            . " WHERE t.table_schema = current_schema() AND t.table_type = 'BASE TABLE'"
            . ' ORDER BY t.table_name, c.ordinal_position',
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
