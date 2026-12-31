<?php

declare(strict_types=1);

namespace Stride\Async;

/**
 * Thin static facade delegating to the active AsyncRuntime. Defaults to the
 * zero-overhead SyncRuntime singleton when no async runtime is installed.
 */
final class Async
{
    private static ?AsyncRuntime $runtime = null;

    private function __construct() {}

    public static function runtime(): AsyncRuntime
    {
        return self::$runtime ??= SyncRuntime::instance();
    }

    public static function setRuntime(?AsyncRuntime $runtime): void
    {
        self::$runtime = $runtime;
    }

    public static function reset(): void
    {
        self::$runtime = null;
        if (class_exists(SyncRuntime::class, false)) {
            SyncRuntime::flushPendingDefers();
        }
        if (class_exists(Context::class, false)) {
            Context::resetAll();
        }
    }

    public static function isAsync(): bool
    {
        return self::$runtime !== null && self::$runtime->isAsync();
    }

    public static function currentId(): int
    {
        return self::$runtime !== null ? self::$runtime->currentId() : 0;
    }

    public static function defer(callable $callback): void
    {
        self::runtime()->defer($callback);
    }

    public static function sleep(float $seconds): void
    {
        self::runtime()->sleep($seconds);
    }

    /**
     * @param array<int|string, callable(): mixed> $tasks
     * @return array<int|string, mixed>
     */
    public static function all(array $tasks): array
    {
        return self::runtime()->all($tasks);
    }

    /**
     * @param array<int|string, callable(): mixed> $tasks
     */
    public static function race(array $tasks): mixed
    {
        return self::runtime()->race($tasks);
    }

    /**
     * @template TItem
     * @template TResult
     * @param iterable<int|string, TItem> $items
     * @param callable(TItem, int|string): TResult $fn
     * @return array<int|string, TResult>
     */
    public static function map(iterable $items, callable $fn, int $concurrency = 0): array
    {
        return self::runtime()->map($items, $fn, $concurrency);
    }

    /**
     * @template T
     * @param callable(): T $task
     * @return T
     */
    public static function timeout(float $seconds, callable $task): mixed
    {
        return self::runtime()->timeout($seconds, $task);
    }

    /**
     * @param callable(): mixed $task
     */
    public static function spawn(callable $task): mixed
    {
        return self::runtime()->spawn($task);
    }
}
