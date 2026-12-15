<?php

declare(strict_types=1);

use Stride\Db\Database;
use Stride\Db\Migration\Migration;
use Stride\Db\Schema\SchemaBuilder;
use Stride\Db\Schema\TableDefinition;

final class CreateUsersAndPosts20261215000001 implements Migration {
    public function up(Database $db): void
    {
        $schema = SchemaBuilder::forDatabase($db);
        $schema->createTable('users', static function (TableDefinition $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('email')->unique();
            $table->integer('age');
            $table->datetime('created_at')->nullable();
            $table->datetime('updated_at')->nullable();
        });
        $schema->createTable('posts', static function (TableDefinition $table): void {
            $table->id();
            $table->string('title', 200);
            $table->foreignId('author_id', 'users');
        });
    }

    public function down(Database $db): void
    {
        $schema = SchemaBuilder::forDatabase($db);
        $schema->dropTable('posts');
        $schema->dropTable('users');
    }
}

return new CreateUsersAndPosts20261215000001();
