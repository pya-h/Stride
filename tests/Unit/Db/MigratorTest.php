<?php

declare(strict_types=1);

use Stride\Db\Migration\Migrator;
use Stride\Db\PdoDatabase;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

function migration_db(): PdoDatabase
{
    return PdoDatabase::fromDsn('sqlite::memory:');
}

test('migrator: runs pending sql migrations and records status', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_create_notes.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL);\n-- migrate:down\nDROP TABLE notes;\n",
        '20260101_000002_create_tags.sql' => "-- migrate:up\nCREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);\n-- migrate:down\nDROP TABLE tags;\n",
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);

    $status = $migrator->status();
    assertSame('pending', $status[0]['status'] ?? null);
    assertSame('pending', $status[1]['status'] ?? null);

    $ran = $migrator->migrate();
    assertSame(['20260101_000001_create_notes.sql', '20260101_000002_create_tags.sql'], $ran);

    $db->execute('INSERT INTO notes (body) VALUES (?)', ['hello']);
    assertSame('hello', $db->fetchOne('SELECT body FROM notes WHERE id = 1')['body'] ?? null);

    assertSame([], $migrator->migrate(), 'second migrate is a no-op');

    $status = $migrator->status();
    assertSame('applied', $status[0]['status'] ?? null);
    assertSame(1, $status[0]['batch'] ?? null);
});

test('migrator: rolls back last batch', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_create_notes.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL);\n-- migrate:down\nDROP TABLE notes;\n",
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);
    $migrator->migrate();
    $db->execute('INSERT INTO notes (body) VALUES (?)', ['hello']);

    $rolled = $migrator->rollback();
    assertSame(['20260101_000001_create_notes.sql'], $rolled);

    // table is gone after down
    $err = null;
    try {
        $db->fetchAll('SELECT * FROM notes');
    } catch (Throwable $e) {
        $err = $e;
    }
    assertTrue($err !== null);

    $status = $migrator->status();
    assertSame('pending', $status[0]['status'] ?? null);
});

test('migrator: supports php migrations', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_create_notes.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Stride\Db\Database;
use Stride\Db\Migration\Migration;

return new class implements Migration {
    public function up(Database $db): void
    {
        $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)');
    }

    public function down(Database $db): void
    {
        $db->execute('DROP TABLE notes');
    }
};
PHP,
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);
    $ran = $migrator->migrate();
    assertSame(['20260101_000001_create_notes.php'], $ran);
    $db->execute('INSERT INTO notes (body) VALUES (?)', ['php']);
    assertSame('php', $db->fetchOne('SELECT body FROM notes')['body'] ?? null);

    $migrator->rollback();
    $status = $migrator->status();
    assertSame('pending', $status[0]['status'] ?? null);
});

test('migrator: rollback rolls back the last N migrations, newest first', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_create_notes.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL);\n-- migrate:down\nDROP TABLE notes;\n",
        '20260101_000002_create_tags.sql' => "-- migrate:up\nCREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);\n-- migrate:down\nDROP TABLE tags;\n",
        '20260101_000003_create_users.sql' => "-- migrate:up\nCREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL);\n-- migrate:down\nDROP TABLE users;\n",
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);
    $migrator->migrate();

    $rolled = $migrator->rollback(1);
    assertSame(['20260101_000003_create_users.sql'], $rolled);

    $status = $migrator->status();
    assertSame('applied', $status[0]['status'] ?? null);
    assertSame('applied', $status[1]['status'] ?? null);
    assertSame('pending', $status[2]['status'] ?? null);

    // rolling back all three in one call removes everything, in reverse order
    $rolled = $migrator->rollback(2);
    assertSame(['20260101_000002_create_tags.sql', '20260101_000001_create_notes.sql'], $rolled);
    assertSame([], $migrator->rollback());
});

test('migrator: a broken sql file fails fast without applying earlier migrations', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_create_notes.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL);\n-- migrate:down\nDROP TABLE notes;\n",
        '20260101_000002_broken.sql' => "-- migrate:up\n-- no statements\n-- migrate:down\n",
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);
    try {
        $migrator->migrate();
        assertTrue(false, 'expected RuntimeException');
    } catch (RuntimeException $e) {
        assertTrue(str_contains($e->getMessage(), 'no up statements'));
    }

    // nothing was applied
    $status = $migrator->status();
    assertSame('pending', $status[0]['status'] ?? null);
    assertSame('pending', $status[1]['status'] ?? null);
});
