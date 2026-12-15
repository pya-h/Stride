<?php

declare(strict_types=1);

namespace Stride\Orm\Schema;

use Stride\Db\Database;

/**
 * Reads the live schema (tables and column types) for diffing against
 * entity metadata. One implementation per dialect; all return the same
 * shape: table => (column => declared type).
 */
interface SchemaInspector
{
    /** @return array<string, array<string, string>> */
    public function inspect(Database $db): array;
}
