<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

use Stride\Db\Database;
use Stride\Db\Schema\SchemaBuilder;
use Stride\Orm\OrmException;

final class SchemaInspectors
{
    public static function forDatabase(Database $db): SchemaInspector
    {
        $driver = (string) $db->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);

        return match ($driver) {
            'sqlite' => new SqliteSchemaInspector(),
            'mysql' => new MysqlSchemaInspector(),
            'pgsql' => new PgsqlSchemaInspector(),
            default => throw new OrmException(
                'No schema inspector for driver ' . ($driver === '' ? '(unknown)' : $driver)
                . ' (supported: sqlite, mysql, pgsql)',
            ),
        };
    }

    public static function dialectName(Database $db): string
    {
        return SchemaBuilder::dialectForDriver(
            (string) $db->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME),
        )->name();
    }
}
