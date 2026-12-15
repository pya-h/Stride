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

test('migrator: rolls back the newest migration by default', function (): void {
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

test('migrator: sql trigger bodies and quoted semicolons survive splitting', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_trigger.sql' => <<<'SQL'
-- migrate:up
CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT);
CREATE TABLE log (id INTEGER PRIMARY KEY, v TEXT);
INSERT INTO t VALUES (2, 'semi;
colon');
CREATE TRIGGER trg AFTER INSERT ON t BEGIN
  INSERT INTO log VALUES (NEW.id, NEW.v);
  UPDATE log SET v = upper(v) WHERE id = NEW.id;
END;
-- migrate:down
DROP TRIGGER trg;
DROP TABLE log;
DROP TABLE t;
SQL,
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);
    $migrator->migrate();
    assertSame("semi;\ncolon", $db->fetchOne('SELECT v FROM t WHERE id = 2')['v'] ?? null);
    $db->execute("INSERT INTO t VALUES (1, 'a;b')");
    assertSame('A;B', $db->fetchOne('SELECT v FROM log WHERE id = 1')['v'] ?? null);
    $migrator->rollback();
    assertSame('pending', $migrator->status()[0]['status'] ?? null);
});

test('migrator: rollback refuses sql migrations without down statements', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_no_down.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY);\n-- migrate:down\n",
    ]);

    $db = migration_db();
    $migrator = new Migrator($db, $dir);
    $migrator->migrate();
    $err = null;
    try {
        $migrator->rollback();
    } catch (RuntimeException $e) {
        $err = $e;
    }
    assertTrue($err !== null && str_contains($err->getMessage(), 'no down statements'));
    // still applied: the ledger row was not silently deleted
    assertSame('applied', $migrator->status()[0]['status'] ?? null);
});

test('migrator: status surfaces applied migrations whose files are missing', function (): void {
    $dir = tempDirectory('migrations');
    $file = $dir . '/20260101_000001_gone.sql';
    writeFiles($dir, [
        '20260101_000001_gone.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY);\n-- migrate:down\nDROP TABLE notes;\n",
    ]);

    $db = migration_db();
    (new Migrator($db, $dir))->migrate();
    unlink($file);

    $status = (new Migrator($db, $dir))->status();
    assertSame('missing', $status[0]['status'] ?? null);
    assertSame('20260101_000001_gone.sql', $status[0]['name'] ?? null);
});

test('migrator: named-class php migrations reload safely in one process', function (): void {
    $dir = tempDirectory('migrations');
    writeFiles($dir, [
        '20260101_000001_named.php' => <<<'PHP'
<?php

declare(strict_types=1);

use Stride\Db\Database;
use Stride\Db\Migration\Migration;

final class StrideReviewNamedMigration implements Migration
{
    public function up(Database $db): void
    {
        $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
    }

    public function down(Database $db): void
    {
        $db->execute('DROP TABLE notes');
    }
}

return new StrideReviewNamedMigration();
PHP,
    ]);

    $db = migration_db();
    (new Migrator($db, $dir))->migrate();
    // A fresh Migrator in the same process must not fatal on re-require.
    $status = (new Migrator($db, $dir))->rollback();
    assertSame(['20260101_000001_named.php'], $status);
});
