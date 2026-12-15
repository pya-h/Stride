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
        foreach ($db->fetchAll("SELECT table_name AS name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name") as $row) {
            $table = (string) ($row['name'] ?? '');
            if ($table === '') {
                continue;
            }
            $columns = [];
            foreach ($db->fetchAll('SELECT column_name AS name, data_type AS type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position', [$table]) as $column) {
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
