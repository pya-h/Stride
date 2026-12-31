<?php

declare(strict_types=1);

namespace Example\Threads;

use Example\Threads\Tasks\HashWorkInput;
use Example\Threads\Tasks\HashWorkResult;
use Example\Threads\Tasks\HashWorkTask;
use Stride\Async\ThreadPool;
use Stride\Async\Threads\ParallelThreadPool;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;

#[Controller]
final class ThreadsController
{
    public function __construct(private readonly ThreadPool $pool) {}

    /** @return array{activePool: array{engine: string, true_threads: bool, zts: bool, max_workers: int}, availableEngines: array{process: bool, swooleTask: bool, extParallelZts: bool, rustNativePool: bool}} */
    #[Get('/capabilities')]
    public function capabilities(): array
    {
        return [
            'activePool' => $this->pool->capabilities(),
            'availableEngines' => [
                'process' => function_exists('pcntl_fork') && function_exists('stream_socket_pair'),
                'swooleTask' => extension_loaded('swoole') || extension_loaded('openswoole'),
                'extParallelZts' => ParallelThreadPool::isAvailable(),
                'rustNativePool' => class_exists('Stride\\Rt\\NativePool', false),
            ],
        ];
    }

    /** @return array{elapsedMs: float, results: list<array{label: string, digest: string, pid: int}>} */
    #[Post('/hash-batch')]
    public function hashBatch(HashBatchRequest $body): array
    {
        $inputs = [];
        foreach ($body->labels as $label) {
            $inputs[] = new HashWorkInput(
                label: (string) $label,
                payload: (string) $label,
                rounds: $body->rounds,
            );
        }

        $started = hrtime(true);
        /** @var list<HashWorkResult> $outputs */
        $outputs = array_values($this->pool->map(HashWorkTask::class, $inputs));
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        $rows = [];
        foreach ($outputs as $item) {
            $rows[] = [
                'label' => $item->label,
                'digest' => $item->digest,
                'pid' => $item->pid,
            ];
        }

        return [
            'elapsedMs' => round($elapsedMs, 2),
            'results' => $rows,
        ];
    }
}
