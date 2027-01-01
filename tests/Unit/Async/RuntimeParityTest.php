<?php

declare(strict_types=1);

use Stride\Async\Async;
use Stride\Async\Swoole\SwooleCompat;
use Stride\Async\Swoole\SwooleRuntime;
use Stride\Async\SyncRuntime;
use Stride\Async\TimeoutException;
use Stride\AsyncFiber\FiberRuntime;

use function Stride\Tests\assertSame;
use function Stride\Tests\test;

test('Sync, Fiber, and available Swoole runtimes preserve Async operation results and errors', function (): void {
    $exercise = static function (): array {
        $all = Async::all([
            'first' => static fn (): string => 'alpha',
            'second' => static fn (): string => 'beta',
        ]);
        $mapped = Async::map(
            ['left' => 3, 'right' => 7],
            static fn (int $value, int|string $key): string => $key . ':' . ($value * 2),
            concurrency: 2,
        );
        $race = Async::race([
            static function (): string {
                Async::sleep(0.001);

                return 'first';
            },
            static function (): string {
                Async::sleep(0.01);

                return 'second';
            },
        ]);

        $timedOut = false;
        try {
            Async::timeout(0.001, static function (): void {
                Async::sleep(0.02);
            });
        } catch (TimeoutException) {
            $timedOut = true;
        }

        $failure = null;
        try {
            Async::all([
                'failure' => static function (): never {
                    throw new RuntimeException('parity failure');
                },
            ]);
        } catch (RuntimeException $error) {
            $failure = $error->getMessage();
        }

        return [$all, $mapped, $race, $timedOut, $failure];
    };

    $previous = Async::runtime();
    try {
        Async::setRuntime(SyncRuntime::instance());
        $expected = $exercise();

        if (class_exists(\Amp\Future::class) && function_exists('Amp\\async')) {
            $fiber = new FiberRuntime();
            Async::setRuntime($fiber);
            $actual = \Amp\async(static fn (): array => $fiber->runInScope($exercise))->await();
            assertSame($expected, $actual, 'Fiber runtime differs from SyncRuntime');
        }

        if (SwooleCompat::isLoaded()) {
            $runner = SwooleCompat::flavor() === 'swoole'
                ? 'Swoole\\Coroutine\\run'
                : 'OpenSwoole\\Coroutine\\run';
            if (function_exists($runner)) {
                $swoole = new SwooleRuntime(enableHooks: false);
                $actual = null;
                $runner(static function () use ($swoole, $exercise, &$actual): void {
                    Async::setRuntime($swoole);
                    $actual = $exercise();
                });
                assertSame($expected, $actual, 'Swoole runtime differs from SyncRuntime');
            }
        }
    } finally {
        Async::setRuntime($previous);
    }
});
