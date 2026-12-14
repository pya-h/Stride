<?php

declare(strict_types=1);

namespace Stride\Db\Migration;

use Stride\Db\Database;

interface Migration
{
    public function up(Database $db): void;

    public function down(Database $db): void;
}
