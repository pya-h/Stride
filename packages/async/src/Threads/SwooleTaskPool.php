<?php

declare(strict_types=1);

namespace Stride\Async\Threads;

use InvalidArgumentException;
use RuntimeException;
use Stride\Async\ThreadPool;
use Throwable;

/**
 * NTS-compatible offload pool backed by Swoole/OpenSwoole task workers.
 * Keeps CPU-heavy PHP and unhooked blocking C extensions (for example SQLite)
 * off the HTTP event-loop coroutines.
 */
final class SwooleTaskPool implements ThreadPool
{
    private const DEFAULT_TIMEOUT_SECONDS = 30.0;

    private bool $closed = false;

    public function __construct(
        private readonly object $server,
        private readonly int $workers = 1,
        private readonly float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if ($workers < 1) {
            throw new InvalidArgumentException('Worker count must be at least 1.');
        }
        if ($timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('Task timeout must be positive.');
        }
        if (!method_exists($server, 'taskCo')) {
            throw new InvalidArgumentException('SwooleTaskPool requires a Swoole/OpenSwoole server instance exposing taskCo().');
        }
    }

    public function capabilities(): array
    {
        return [
            'engine' => 'swoole-task',
            'true_threads' => false,
            'zts' => (bool) PHP_ZTS,
            'max_workers' => $this->workers,
        ];
    }

    public function submit(string $taskClass, mixed $payload = null): mixed
    {
        $results = $this->map($taskClass, [0 => $payload]);

        return $results[0];
    }

    public function map(string $taskClass, iterable $payloads): array
    {
        if ($this->closed) {
            throw new RuntimeException('SwooleTaskPool has been shut down.');
        }
        if (!class_exists($taskClass)) {
            throw new InvalidArgumentException("Parallel task class does not exist: {$taskClass}");
        }

        $keys = [];
        $messages = [];
        foreach ($payloads as $key => $payload) {
            $keys[] = $key;
            $messages[] = ['task' => $taskClass, 'payload' => $payload];
        }
        if ($messages === []) {
            return [];
        }

        $replies = $this->server->taskCo($messages, $this->timeoutSeconds);
        if (!is_array($replies) || count($replies) !== count($messages)) {
            throw new RuntimeException('Swoole task worker pool failed or timed out.');
        }

        $results = [];
        foreach ($keys as $index => $key) {
            $reply = $replies[$index] ?? null;
            if (!is_array($reply)) {
                throw new RuntimeException("Swoole task worker returned an invalid response for slot {$index}.");
            }
            if (($reply['ok'] ?? false) !== true) {
                throw new RuntimeException((string) ($reply['message'] ?? 'Swoole task failed.'));
            }
            $results[$key] = $reply['value'] ?? null;
        }

        return $results;
    }

    public function shutdown(): void
    {
        $this->closed = true;
    }

    /**
     * Task-worker entry point to call from Swoole's `on('task')` callback.
     *
     * @param array<string, mixed> $message
     * @return array{ok: bool, value?: mixed, class?: string, message?: string}
     */
    public static function dispatch(array $message): array
    {
        $taskClass = $message['task'] ?? '';
        $payload = $message['payload'] ?? null;

        try {
            if (!is_string($taskClass) || !class_exists($taskClass)) {
                throw new InvalidArgumentException('Parallel task class not found: ' . (string) $taskClass);
            }
            $task = new $taskClass();
            if (!is_callable($task)) {
                throw new InvalidArgumentException("Parallel task {$taskClass} must define __invoke().");
            }

            return ['ok' => true, 'value' => $task($payload)];
        } catch (Throwable $error) {
            return [
                'ok' => false,
                'class' => $error::class,
                'message' => $error->getMessage(),
            ];
        }
    }
}
