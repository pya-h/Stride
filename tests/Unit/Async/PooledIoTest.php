<?php

declare(strict_types=1);

use Stride\Async\Async;
use Stride\Async\Db\DatabaseFactory;
use Stride\Async\Db\PooledPdoDatabase;
use Stride\Async\Http\AsyncHttpTransport;
use Stride\Async\Pool\ConnectionPool;
use Stride\Async\Pool\PoolConfig;
use Stride\Async\Pool\PoolExhaustedException;
use Stride\Config\Config;
use Stride\Db\DatabaseException;
use Stride\Db\PdoDatabase;
use Stride\Db\QueryException;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertNull;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('pool: ConnectionPool reuses LIFO, respects max, health checks and discards on error', function (): void {
    $seq = 0;
    $destroyed = [];
    $healthy = true;

    $pool = new ConnectionPool(
        new PoolConfig(min: 1, max: 2, borrowTimeoutMs: 50, idleTimeoutSeconds: 60.0, maxLifetimeSeconds: 60.0),
        static function () use (&$seq): object {
            $id = ++$seq;

            return (object) ['id' => $id];
        },
        healthCheck: static function () use (&$healthy): bool {
            return $healthy;
        },
        destructor: static function (object $conn) use (&$destroyed): void {
            $destroyed[] = $conn->id;
        },
    );

    $pool->warm();
    assertSame(['active' => 0, 'idle' => 1, 'waiters' => 0, 'created' => 1, 'discarded' => 0, 'max' => 2], $pool->stats());

    $first = $pool->borrow();
    $second = $pool->borrow();
    assertSame(1, $first->id);
    assertSame(2, $second->id);

    assertThrows(PoolExhaustedException::class, static fn () => $pool->borrow());

    $pool->release($first);
    $pool->release($second);
    assertSame(2, $pool->borrow()->id, 'LIFO reuse should return most recently used connection');
    $pool->release($second);

    // unhealthy idle connections are discarded and replaced
    $healthy = false;
    $fresh = $pool->borrow();
    assertSame(3, $fresh->id);
    assertSame([2, 1], $destroyed);
    $healthy = true;

    $pool->release($fresh);
    assertThrows(RuntimeException::class, static function () use ($pool): void {
        $pool->withConnection(static function (): never {
            throw new RuntimeException('socket died');
        }, discardOnError: true);
    });
    assertSame(0, $pool->stats()['active']);
    assertSame(3, $pool->stats()['discarded']);

    $pool->close();
    assertThrows(PoolExhaustedException::class, static fn () => $pool->borrow());
});

test('pool: PooledPdoDatabase guards sqlite::memory:, raw connection() and preserves tx pinning & insert id', function (): void {
    assertThrows(InvalidArgumentException::class, static function (): void {
        PooledPdoDatabase::fromDsn('sqlite::memory:', poolConfig: new PoolConfig(max: 2));
    });

    $db = PooledPdoDatabase::fromDsn('sqlite::memory:', poolConfig: new PoolConfig(max: 1));
    assertSame('sqlite', $db->driverName());
    assertThrows(DatabaseException::class, static fn () => $db->connection());

    $db->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)');
    $id1 = $db->insert('INSERT INTO notes (body) VALUES (?)', ['alpha']);
    $id2 = $db->insert('INSERT INTO notes (body) VALUES (?)', ['beta']);
    assertSame('1', $id1);
    assertSame('2', $id2);
    assertSame(['id' => 1, 'body' => 'alpha'], $db->fetchOne('SELECT id, body FROM notes WHERE id = ?', [1]));
    assertSame(0, $db->poolStats()['active']);

    // transaction pinning commits and rolls back cleanly without deadlocking max=1
    $db->transaction(static function ($tx): void {
        assertTrue($tx instanceof PooledPdoDatabase && $tx->inTransaction());
        $tx->insert('INSERT INTO notes (body) VALUES (?)', ['committed']);
        assertThrows(DatabaseException::class, static function () use ($tx): void {
            $tx->transaction(static fn () => null);
        });
    });
    assertFalse($db->inTransaction());
    assertSame(3, count($db->fetchAll('SELECT id FROM notes')));
    assertSame(0, $db->poolStats()['active']);

    assertThrows(RuntimeException::class, static function () use ($db): void {
        $db->transaction(static function ($tx): never {
            $tx->insert('INSERT INTO notes (body) VALUES (?)', ['rolled-back']);
            throw new RuntimeException('abort tx');
        });
    });
    assertFalse($db->inTransaction());
    assertSame(3, count($db->fetchAll('SELECT id FROM notes')));
    assertNull($db->fetchOne('SELECT id FROM notes WHERE body = ?', ['rolled-back']));
    assertSame(0, $db->poolStats()['active']);

    assertThrows(QueryException::class, static fn () => $db->fetchAll('SELECT * FROM nonexistent_table'));
    assertSame(0, $db->poolStats()['active']);
});

test('pool: DatabaseFactory switches transparently between sync and async runtimes', function (): void {
    Async::reset();
    $config = new Config([
        'database' => [
            'default' => 'default',
            'connections' => [
                'default' => ['dsn' => 'sqlite::memory:'],
            ],
        ],
    ]);

    $syncDb = DatabaseFactory::create($config);
    assertTrue($syncDb instanceof PdoDatabase);

    Async::setRuntime(new class () implements \Stride\Async\AsyncRuntime {
        public function isAsync(): bool
        {
            return true;
        }

        public function currentId(): int
        {
            return 1;
        }

        public function defer(callable $callback): void {}

        public function sleep(float $seconds): void {}

        public function all(array $tasks): array
        {
            return [];
        }

        public function race(array $tasks): mixed
        {
            return null;
        }

        public function map(iterable $items, callable $fn, int $concurrency = 0): array
        {
            return [];
        }

        public function timeout(float $seconds, callable $task): mixed
        {
            return $task();
        }

        public function spawn(callable $task): mixed
        {
            return $task();
        }
    });

    try {
        $asyncDb = DatabaseFactory::create($config);
        assertTrue($asyncDb instanceof PooledPdoDatabase);
        if (!$asyncDb instanceof PooledPdoDatabase) {
            throw new RuntimeException('Expected PooledPdoDatabase.');
        }
        assertSame(1, $asyncDb->poolStats()['max']);
    } finally {
        Async::reset();
    }
});

test('http: AsyncHttpTransport parses redirects/headers and rejects CRLF injection', function (): void {
    [$status, $headers] = AsyncHttpTransport::parseResponseHeaders([
        'HTTP/1.1 302 Found',
        'Location: https://example.com/next',
        'HTTP/1.1 200 OK',
        'Content-Type: application/json',
        'X-Custom: ok',
    ]);
    assertSame(200, $status);
    assertSame(['content-type' => 'application/json', 'x-custom' => 'ok'], $headers);

    $transport = AsyncHttpTransport::create(5.0);
    assertThrows(InvalidArgumentException::class, static function () use ($transport): void {
        $transport('GET', 'http://127.0.0.1:1/', ['X-Bad' => "a\r\nb"], null);
    });
    assertThrows(InvalidArgumentException::class, static fn () => AsyncHttpTransport::create(0.0));
});

test('pool: factory failures release creating slots, tx stays local, and Stride\\Db\\DatabaseFactory switches cleanly', function (): void {
    $state = new class () {
        public bool $fail = true;
        public int $seq = 0;
    };
    $pool = new ConnectionPool(
        new PoolConfig(min: 0, max: 1, borrowTimeoutMs: 20),
        static function () use ($state): object {
            if ($state->fail) {
                throw new RuntimeException('connect refused');
            }

            return (object) ['id' => ++$state->seq];
        },
    );
    assertThrows(RuntimeException::class, static fn () => $pool->borrow());
    $state->fail = false;
    $conn = $pool->borrow();
    assertSame(1, $conn->id);
    $pool->release($conn);
    $pool->close();

    // pinned transaction connection must not leak through Context::inheritable()
    $db = PooledPdoDatabase::fromDsn('sqlite::memory:', poolConfig: new PoolConfig(max: 1));
    \Stride\Async\Context::clear();
    \Stride\Async\Context::set('trace', 'abc');
    $db->transaction(static function ($tx): void {
        assertSame(['trace' => 'abc'], \Stride\Async\Context::inheritable());
    });
    \Stride\Async\Context::clear();

    // Stride\Db\DatabaseFactory switches between PdoDatabase and PooledPdoDatabase
    Async::reset();
    $config = new Config([
        'database' => [
            'default' => 'default',
            'connections' => [
                'default' => ['dsn' => 'sqlite::memory:'],
            ],
        ],
    ]);
    $syncDb = \Stride\Db\DatabaseFactory::create($config);
    assertTrue($syncDb instanceof PdoDatabase);
    if (!$syncDb instanceof PdoDatabase) {
        throw new RuntimeException('Expected PdoDatabase.');
    }
    assertFalse($syncDb->inTransaction());

    Async::setRuntime(new class () implements \Stride\Async\AsyncRuntime {
        public function isAsync(): bool
        {
            return true;
        }
        public function currentId(): int
        {
            return 1;
        }
        public function defer(callable $callback): void {}
        public function sleep(float $seconds): void {}
        public function all(array $tasks): array
        {
            return [];
        }
        public function race(array $tasks): mixed
        {
            return null;
        }
        public function map(iterable $items, callable $fn, int $concurrency = 0): array
        {
            return [];
        }
        public function timeout(float $seconds, callable $task): mixed
        {
            return $task();
        }
        public function spawn(callable $task): mixed
        {
            return $task();
        }
    });
    try {
        $asyncDb = \Stride\Db\DatabaseFactory::create($config);
        assertTrue($asyncDb instanceof PooledPdoDatabase);
    } finally {
        Async::reset();
    }
});
