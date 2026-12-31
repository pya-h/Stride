<?php

declare(strict_types=1);

namespace Stride\Async;

/**
 * Unified parallel execution contract across true PHP OS threads (ext-parallel
 * on ZTS), Swoole task workers, pre-forked IPC processes and Rust NativePool.
 */
interface ThreadPool
{
    /**
     * @param class-string $taskClass
     */
    public function submit(string $taskClass, mixed $payload = null): mixed;

    /**
     * Maps payloads across parallel workers while preserving input keys.
     *
     * @param class-string $taskClass
     * @param iterable<int|string, mixed> $payloads
     * @return array<int|string, mixed>
     */
    public function map(string $taskClass, iterable $payloads): array;

    public function shutdown(): void;

    /**
     * Honest runtime capabilities (engine name, whether true OS threads are used,
     * ZTS build flag and configured worker count).
     *
     * @return array{engine: string, true_threads: bool, zts: bool, max_workers: int}
     */
    public function capabilities(): array;
}
