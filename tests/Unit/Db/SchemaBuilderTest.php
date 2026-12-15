<?php

declare(strict_types=1);

use Stride\Db\PdoDatabase;
use Stride\Db\Schema\ColumnDefinition;
use Stride\Db\Schema\MysqlDialect;
use Stride\Db\Schema\PgsqlDialect;
use Stride\Db\Schema\SchemaBuilder;
use Stride\Db\Schema\SqliteDialect;
use Stride\Db\Schema\TableDefinition;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

test('schema: sqlite create/add/rename/drop round-trip', function (): void {
    $db = PdoDatabase::fromDsn('sqlite::memory:');
    $schema = SchemaBuilder::forDatabase($db);
    $schema->createTable('notes', static function (TableDefinition $table): void {
        $table->id();
        $table->string('body', 100);
        $table->string('slug', 50)->unique();
        $table->boolean('published')->default(false);
        $table->datetime('created_at')->nullable();
    });
    $schema->addColumn('notes', 'views', 'integer', ['default' => 0]);

    $db->execute('INSERT INTO notes (body, slug) VALUES (?, ?)', ['hello', 'hello']);
    $row = $db->fetchOne('SELECT body, published, views FROM notes');
    assertSame(['body' => 'hello', 'published' => 0, 'views' => 0], $row);

    $schema->renameColumn('notes', 'body', 'title');
    $schema->createIndex('notes_title_idx', 'notes', ['title']);
    $schema->renameTable('notes', 'articles');
    $schema->dropColumn('articles', 'views');
    $schema->dropIndex('notes_title_idx');
    $schema->dropTable('articles');
    assertSame(null, $db->fetchOne("SELECT name FROM sqlite_master WHERE type='table' AND name='articles'"));
});

test('schema: generated SQL differs per dialect', function (): void {
    $definition = new TableDefinition('users');
    $definition->id();
    $definition->string('email', 190)->unique();
    $definition->boolean('active')->default(true);
    $definition->datetime('seen_at')->nullable();
    $definition->json('prefs')->nullable();
    $definition->foreignId('author_id', 'accounts');

    $sqlite = $definition->toSql(new SqliteDialect());
    assertTrue(str_contains($sqlite, '"id" INTEGER PRIMARY KEY AUTOINCREMENT'), $sqlite);
    assertTrue(str_contains($sqlite, '"email" VARCHAR(190) NOT NULL UNIQUE'), $sqlite);
    assertTrue(str_contains($sqlite, '"active" INTEGER NOT NULL DEFAULT 1'), $sqlite);
    assertTrue(str_contains($sqlite, '"seen_at" TEXT'), $sqlite);
    assertTrue(str_contains($sqlite, '"prefs" TEXT'), $sqlite);
    assertTrue(str_contains($sqlite, 'FOREIGN KEY ("author_id") REFERENCES "accounts" ("id")'), $sqlite);

    $mysql = $definition->toSql(new MysqlDialect());
    assertTrue(str_contains($mysql, '`id` INT AUTO_INCREMENT PRIMARY KEY'), $mysql);
    assertTrue(str_contains($mysql, '`active` TINYINT(1) NOT NULL DEFAULT 1'), $mysql);
    assertTrue(str_contains($mysql, '`prefs` JSON'), $mysql);

    $pgsql = $definition->toSql(new PgsqlDialect());
    assertTrue(str_contains($pgsql, '"id" INTEGER GENERATED ALWAYS AS IDENTITY PRIMARY KEY'), $pgsql);
    assertTrue(str_contains($pgsql, '"active" BOOLEAN NOT NULL DEFAULT TRUE'), $pgsql);
    assertTrue(str_contains($pgsql, '"prefs" JSONB'), $pgsql);
    assertTrue(str_contains($pgsql, '"seen_at" TIMESTAMP'), $pgsql);
});

test('schema: column definition renders options', function (): void {
    $column = new ColumnDefinition('price', 'decimal', [
        'precision' => 8,
        'scale' => 3,
        'nullable' => true,
        'default' => 1.5,
    ]);
    assertSame('"price" NUMERIC(8,3) DEFAULT 1.5', $column->toSql(new SqliteDialect()));
    assertSame('`price` DECIMAL(8,3) DEFAULT 1.5', $column->toSql(new MysqlDialect()));
});
