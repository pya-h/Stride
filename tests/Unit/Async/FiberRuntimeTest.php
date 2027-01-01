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

test('fiber factories reject blocking PDO and Redis adapters until async drivers are installed', function (): void {
    $previous = Async::runtime();
    Async::setRuntime(new FiberRuntime());

    try {
        $databaseError = assertThrows(\RuntimeException::class, static fn () => DatabaseFactory::create(new Config([])));
        assertTrue(str_contains($databaseError->getMessage(), 'blocking PDO'));
        $directDatabaseError = assertThrows(
            \RuntimeException::class,
            static fn () => PdoDatabase::fromDsn('sqlite::memory:'),
        );
        assertTrue(str_contains($directDatabaseError->getMessage(), 'blocking PDO'));

        $cacheError = assertThrows(
            \RuntimeException::class,
            static fn () => CacheFactory::create(new Config(['cache' => ['driver' => 'redis']])),
        );
        assertTrue(str_contains($cacheError->getMessage(), 'blocking Redis'));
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
