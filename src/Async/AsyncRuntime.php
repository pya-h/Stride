<?php

declare(strict_types=1);

namespace Stride\Async;

/**
 * Runtime contract backing coroutine/fiber scheduling and Option B transparent
 * async I/O. The default SyncRuntime executes everything sequentially with
 * zero runtime overhead.
 */
interface AsyncRuntime
{
    public function isAsync(): bool;

    /** Returns a unique identifier for the active execution context (0 on sync). */
    public function currentId(): int;

    /** Registers a callback to execute LIFO when the current scope exits. */
    public function defer(callable $callback): void;

    public function sleep(float $seconds): void;

    /**
     * Runs all keyed or indexed callables and returns their results with the
     * original keys preserved.
     *
     * @param array<int|string, callable(): mixed> $tasks
     * @return array<int|string, mixed>
     */
    public function all(array $tasks): array;

    /**
     * Runs callables concurrently (sequentially on sync) and returns the first
     * result to complete.
     *
     * @param array<int|string, callable(): mixed> $tasks
     */
    public function race(array $tasks): mixed;

    /**
     * Maps an iterable through `$fn($item, $key)` with an optional concurrency
     * limit (`0` = unbounded) and preserves input keys.
     *
     * @template TItem
     * @template TResult
     * @param iterable<int|string, TItem> $items
     * @param callable(TItem, int|string): TResult $fn
     * @return array<int|string, TResult>
     */
    public function map(iterable $items, callable $fn, int $concurrency = 0): array;

    /**
     * Runs `$task` bounded by `$seconds`; throws TimeoutException on expiry.
     *
     * @template T
     * @param callable(): T $task
     * @return T
     */
    public function timeout(float $seconds, callable $task): mixed;

    /**
     * Spawns a child task (executes inline on sync) and returns its result or
     * opaque handle depending on runtime scheduling.
     *
     * @param callable(): mixed $task
     */
    public function spawn(callable $task): mixed;
}
