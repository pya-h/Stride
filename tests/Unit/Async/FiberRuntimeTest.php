<?php

declare(strict_types=1);

use Stride\Async\Async;
use Stride\Async\Context;
use Stride\Async\TimeoutException;
use Stride\AsyncFiber\FiberRuntime;
use Stride\Cache\CacheFactory;
use Stride\Config\Config;
use Stride\Db\DatabaseFactory;
use Stride\Db\PdoDatabase;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('fiber factories never silently use blocking PDO or phpredis adapters', function (): void {
    $previous = Async::runtime();
    Async::setRuntime(new FiberRuntime());

    try {
        $databaseError = assertThrows(
            \RuntimeException::class,
            static fn () => DatabaseFactory::create(new Config(['database' => ['dsn' => 'sqlite::memory:']])),
        );
        assertTrue(str_contains($databaseError->getMessage(), 'do not support'));
        $directDatabaseError = assertThrows(
            \RuntimeException::class,
            static fn () => PdoDatabase::fromDsn('sqlite::memory:'),
        );
        assertTrue(str_contains($directDatabaseError->getMessage(), 'blocking PDO'));

        if (class_exists(\Redis::class)) {
            $directCacheError = assertThrows(
                \RuntimeException::class,
                static fn () => new \Stride\Cache\RedisCache(new \Redis()),
            );
            assertTrue(str_contains($directCacheError->getMessage(), 'blocking phpredis'));
        }

        if (class_exists(\Amp\Redis\RedisClient::class)) {
            assertTrue(CacheFactory::create(new Config(['cache' => ['driver' => 'redis']])) instanceof \Stride\AsyncFiber\Cache\FiberRedisCache);
        } else {
            $cacheError = assertThrows(
                \RuntimeException::class,
                static fn () => CacheFactory::create(new Config(['cache' => ['driver' => 'redis']])),
            );
            assertTrue(str_contains($cacheError->getMessage(), 'amphp/redis'));
        }
    } finally {
        Async::setRuntime($previous);
    }
});

test('Fiber SQL parameter compiler handles positional and repeated named placeholders safely', function (): void {
    [$query, $values] = \Stride\AsyncFiber\Db\SqlParameters::compile(
        "SELECT ':ignored', value FROM items WHERE id = :id OR parent_id = :id -- :comment\nAND kind = :kind",
        ['id' => 42, 'kind' => 'leaf'],
        'pgsql',
    );
    assertSame(
        "SELECT ':ignored', value FROM items WHERE id = ? OR parent_id = ? -- :comment\nAND kind = ?",
        $query,
    );
    assertSame([42, 42, 'leaf'], $values);

    [$query, $values] = \Stride\AsyncFiber\Db\SqlParameters::compile(
        "SELECT '?' FROM items WHERE id = ? # :ignored\n",
        [17],
        'mysql',
    );
    assertSame("SELECT '?' FROM items WHERE id = ? # :ignored\n", $query);
    assertSame([17], $values);

    $error = assertThrows(
        \InvalidArgumentException::class,
        static fn () => \Stride\AsyncFiber\Db\SqlParameters::compile('SELECT ?', [], 'mysql'),
    );
    assertTrue(str_contains($error->getMessage(), 'Not enough'));

    [$query, $values] = \Stride\AsyncFiber\Db\SqlParameters::compile(
        'SELECT $$ :literal $$, value::text FROM items WHERE id = :id AND parent_id = :id # this is not a MySQL comment in PostgreSQL',
        ['id' => 9],
        'pgsql',
    );
    assertSame(
        'SELECT $$ :literal $$, value::text FROM items WHERE id = ? AND parent_id = ? # this is not a MySQL comment in PostgreSQL',
        $query,
    );
    assertSame([9, 9], $values);

    assertThrows(
        \InvalidArgumentException::class,
        static fn () => \Stride\AsyncFiber\Db\SqlParameters::compile('SELECT :known', ['known' => 1, 'unused' => 2], 'mysql'),
    );
});

test('Fiber database factory constructs protocol pools without connecting and rejects unsupported options', function (): void {
    if (!class_exists('Amp\\Mysql\\MysqlConnectionPool')) {
        return;
    }

    $previous = Async::runtime();
    Async::setRuntime(new FiberRuntime());
    try {
        $database = DatabaseFactory::create(new Config([
            'database' => [
                'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=app;charset=utf8mb4',
                'username' => 'app',
                'password' => 'secret',
            ],
        ]));
        assertSame('mysql', $database->driverName());
        assertThrows(
            \Stride\Db\ConnectionException::class,
            static fn () => DatabaseFactory::create(new Config([
                'database' => ['dsn' => 'mysql:host=127.0.0.1;dbname=app;connect_timeout=3'],
            ])),
        );
        assertThrows(
            \Stride\Db\ConnectionException::class,
            static fn () => DatabaseFactory::create(new Config([
                'database' => [
                    'dsn' => 'mysql:host=127.0.0.1;dbname=app',
                    'options' => [\PDO::ATTR_TIMEOUT => 1],
                ],
            ])),
        );
    } finally {
        Async::setRuntime($previous);
    }
});

if (class_exists(\Amp\Future::class) && function_exists('Amp\\async')) {
    test('fiber runtime runs concurrent tasks with context, bounds, timeout and defers', function (): void {
        $runtime = new FiberRuntime();
        Async::setRuntime($runtime);
        $deferred = [];

        try {
            $result = \Amp\async(static function () use ($runtime, &$deferred): array {
                return $runtime->runInScope(static function () use (&$deferred): array {
                    Context::set('trace', 'parent');
                    Async::defer(static function () use (&$deferred): void {
                        $deferred[] = 'first';
                    });
                    Async::defer(static function () use (&$deferred): void {
                        $deferred[] = 'second';
                    });

                    $all = Async::all([
                        'one' => static function (): string {
                            Async::sleep(0.01);

                            return (string) Context::get('trace');
                        },
                        'two' => static function (): string {
                            Async::sleep(0.005);

                            return 'two';
                        },
                    ]);

                    $running = 0;
                    $maximum = 0;
                    $mapped = Async::map(
                        [1, 2, 3, 4],
                        static function (int $value) use (&$running, &$maximum): int {
                            $running++;
                            $maximum = max($maximum, $running);
                            Async::sleep(0.002);
                            $running--;

                            return $value * 2;
                        },
                        concurrency: 2,
                    );

                    $race = Async::race([
                        static function (): string {
                            Async::sleep(0.001);

                            return 'winner';
                        },
                        static function (): string {
                            Async::sleep(0.02);

                            return 'later';
                        },
                    ]);

                    $spawned = Async::spawn(static fn (): mixed => Context::get('trace'));
                    $spawnedValue = $spawned->await();

                    try {
                        Async::timeout(0.001, static function (): void {
                            Async::sleep(0.03);
                        });
                        $timedOut = false;
                    } catch (TimeoutException) {
                        $timedOut = true;
                    }

                    return [$all, $mapped, $maximum, $race, $spawnedValue, $timedOut];
                });
            })->await();

            assertSame(['one' => 'parent', 'two' => 'two'], $result[0]);
            assertSame([2, 4, 6, 8], $result[1]);
            assertSame(2, $result[2]);
            assertSame('winner', $result[3]);
            assertSame('parent', $result[4]);
            assertTrue($result[5]);
            assertSame(['second', 'first'], $deferred);
        } finally {
            Async::reset();
        }
    });

    test('fiber server runtime is selectable when its optional dependencies are installed', function (): void {
        assertSame('fiber', (new \Stride\AsyncFiber\FiberServerRuntime())->name());
        assertTrue((new \Stride\AsyncFiber\FiberServerRuntime())->isAvailable());
    });
}
