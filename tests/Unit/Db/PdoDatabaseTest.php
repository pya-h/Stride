<?php

declare(strict_types=1);

use Stride\Config\Config;
use Stride\Db\ConnectionException;
use Stride\Db\Database;
use Stride\Db\DatabaseConfig;
use Stride\Db\DatabaseException;
use Stride\Db\PdoDatabase;
use Stride\Db\QueryException;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

function db_config(string $dsn = 'sqlite::memory:'): Config
{
    return new Config([
        'database' => [
            'default' => 'app',
            'connections' => [
                'app' => ['dsn' => $dsn],
            ],
        ],
    ]);
}

function db(string $dsn = 'sqlite::memory:'): PdoDatabase
{
    return new PdoDatabase(db_config($dsn));
}

test('db: lazy connect and basic queries', function (): void {
    $db = db();
    // no connection until first use; first query connects lazily
    $db->execute('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL)');
    $id = $db->insert('INSERT INTO users (email) VALUES (?)', ['a@example.com']);
    assertSame('1', $id);
    $row = $db->fetchOne('SELECT id, email FROM users WHERE id = ?', [1]);
    assertSame(['id' => 1, 'email' => 'a@example.com'], $row);
    assertSame(null, $db->fetchOne('SELECT id FROM users WHERE id = ?', [999]));
    $all = $db->fetchAll('SELECT email FROM users ORDER BY id');
    assertSame([['email' => 'a@example.com']], $all);
});

test('db: named and positional params', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT, active INTEGER, note TEXT)');
    $db->execute('INSERT INTO t (name, active, note) VALUES (:name, :active, :note)', [
        'name' => 'Ada',
        'active' => true,
        'note' => null,
    ]);
    $row = $db->fetchOne('SELECT name, active, note FROM t WHERE name = :name', [':name' => 'Ada']);
    assertSame('Ada', $row['name'] ?? null);
    assertSame(1, $row['active'] ?? null);
    assertSame(null, $row['note'] ?? null);
});

test('db: transaction commits and rolls back', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');

    $result = $db->transaction(function (Database $tx): string {
        $tx->execute('INSERT INTO t (name) VALUES (?)', ['ok']);
        return 'done';
    });
    assertSame('done', $result);
    assertSame([['name' => 'ok']], $db->fetchAll('SELECT name FROM t'));

    $message = null;
    try {
        $db->transaction(function (Database $tx): void {
            $tx->execute('INSERT INTO t (name) VALUES (?)', ['bad']);
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    }
    assertSame('boom', $message);
    assertSame([['name' => 'ok']], $db->fetchAll('SELECT name FROM t'));
});

test('db: nested transaction rejected', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY)');
    $err = null;
    try {
        $db->transaction(function (Database $tx): void {
            $tx->transaction(fn (Database $inner) => null);
        });
    } catch (DatabaseException $e) {
        $err = $e;
    }
    assertTrue($err instanceof DatabaseException);
});

test('db: query error wraps PDOException', function (): void {
    $db = db();
    $err = null;
    try {
        $db->fetchAll('SELECT * FROM missing_table');
    } catch (QueryException $e) {
        $err = $e;
    }
    assertTrue($err instanceof QueryException);
    if ($err instanceof QueryException) {
        assertTrue(str_contains($err->sql, 'missing_table'));
    }
});

test('db: bad config throws', function (): void {
    $err = null;
    try {
        DatabaseConfig::fromConfig(new Config([]));
    } catch (ConnectionException $e) {
        $err = $e;
    }
    assertTrue($err instanceof ConnectionException);
});

test('db: disconnect and reconnect', function (): void {
    $path = sys_get_temp_dir() . '/stride-db-test-' . bin2hex(random_bytes(4)) . '.sqlite';
    try {
        $config = new Config(['database' => ['connections' => ['app' => ['dsn' => 'sqlite:' . $path]], 'default' => 'app']]);
        $db = new PdoDatabase($config);
        $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        $db->execute('INSERT INTO t (name) VALUES (?)', ['a']);
        $db->disconnect(); // forces reconnect on next use
        $row = $db->fetchOne('SELECT name FROM t WHERE id = 1');
        assertSame('a', $row['name'] ?? null);
    } finally {
        @unlink($path);
    }
});

test('db: fromDsn factory', function (): void {
    $db = PdoDatabase::fromDsn('sqlite::memory:');
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY)');
    $db->execute('INSERT INTO t (id) VALUES (1)');
    assertSame(['id' => 1], $db->fetchOne('SELECT id FROM t'));
});

test('db: core src has no references to optional db package', function (): void {
    $root = dirname(__DIR__, 3);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        assertFalse(str_contains($contents, 'Stride\\Db\\'), 'core src must not reference Stride\\Db: ' . $file->getPathname());
    }
});

enum StrideReviewSuit: string
{
    case Hearts = 'hearts';
}

test('db: binds backed enums and DateTime values', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, suit TEXT, at TEXT)');
    $db->execute('INSERT INTO t (suit, at) VALUES (?, ?)', [
        StrideReviewSuit::Hearts,
        new DateTimeImmutable('2026-01-02 03:04:05'),
    ]);
    $row = $db->fetchOne('SELECT suit, at FROM t WHERE id = 1');
    assertSame('hearts', $row['suit'] ?? null);
    assertTrue(str_starts_with((string) ($row['at'] ?? ''), '2026-01-02 03:04:05'));
});

test('db: repeated SQL reuses one prepared statement', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
    $db->execute('INSERT INTO t (v) VALUES (?)', ['a']);
    $db->execute('INSERT INTO t (v) VALUES (?)', ['b']);
    $cache = new ReflectionProperty(PdoDatabase::class, 'statements');
    assertSame(['v' => 'a'], $db->fetchOne('SELECT v FROM t WHERE id = ?', [1]));
    $first = $cache->getValue($db)['SELECT v FROM t WHERE id = ?'];
    assertSame(['v' => 'b'], $db->fetchOne('SELECT v FROM t WHERE id = ?', [2]));
    $second = $cache->getValue($db)['SELECT v FROM t WHERE id = ?'];
    assertTrue($first instanceof PDOStatement);
    assertTrue($first === $second, 'the same SQL text must reuse the same statement object');
});

test('db: the statement cache is bounded', function (): void {
    $db = db();
    for ($i = 0; $i < 70; $i++) {
        $db->fetchAll('SELECT ' . $i);
    }
    assertSame(64, count((new ReflectionProperty(PdoDatabase::class, 'statements'))->getValue($db)));
});

test('db: a reused statement resets its cursor between executions', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
    $db->execute('INSERT INTO t (v) VALUES (?)', ['a']);
    $db->execute('INSERT INTO t (v) VALUES (?)', ['b']);
    // fetchOne leaves an open cursor behind; the next run of the same SQL must
    // start from a fresh result set rather than continue the old one.
    assertSame(['v' => 'a'], $db->fetchOne('SELECT v FROM t WHERE id = ?', [1]));
    assertSame(['v' => 'b'], $db->fetchOne('SELECT v FROM t WHERE id = ?', [2]));
    assertSame([['v' => 'a'], ['v' => 'b']], $db->fetchAll('SELECT v FROM t ORDER BY id'));
});

test('db: a cached statement survives a failed execution', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT NOT NULL UNIQUE)');
    $db->execute('INSERT INTO t (v) VALUES (?)', ['a']);
    $failed = false;
    try {
        $db->execute('INSERT INTO t (v) VALUES (?)', ['a']); // duplicate
    } catch (QueryException) {
        $failed = true;
    }
    assertTrue($failed);
    $db->execute('INSERT INTO t (v) VALUES (?)', ['b']);
    assertSame(2, count($db->fetchAll('SELECT id FROM t')));
});

test('db: disconnect drops cached statements', function (): void {
    $db = db();
    $db->execute('CREATE TABLE t (id INTEGER PRIMARY KEY)');
    $db->fetchAll('SELECT id FROM t');
    assertTrue(count((new ReflectionProperty(PdoDatabase::class, 'statements'))->getValue($db)) > 0);
    $db->disconnect();
    assertSame([], (new ReflectionProperty(PdoDatabase::class, 'statements'))->getValue($db));
});
