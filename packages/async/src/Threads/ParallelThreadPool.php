<?php

declare(strict_types=1);

namespace Stride\Async\Threads;

use InvalidArgumentException;
use RuntimeException;
use Stride\Async\ThreadPool;

/**
 * True PHP OS thread pool backed by ext-parallel (parallel\Runtime).
 * Requires a ZTS PHP build with ext-parallel loaded; standard NTS builds must
 * use SwooleTaskPool, ProcessThreadPool or the Rust NativePool instead.
 */
final class ParallelThreadPool implements ThreadPool
{
    /** @var list<object> */
    private array $runtimes = [];

    private int $cursor = 0;
    private bool $closed = false;

    public function __construct(
        private readonly int $workers = 2,
        private readonly ?string $bootstrap = null,
    ) {
        if ($workers < 1) {
            throw new InvalidArgumentException('Worker count must be at least 1.');
        }
        if (!self::isAvailable()) {
            throw new RuntimeException(
                'ParallelThreadPool requires a ZTS PHP build with ext-parallel loaded '
                . '(current PHP_ZTS=' . (PHP_ZTS ? '1' : '0') . '). Use SwooleTaskPool, ProcessThreadPool, '
                . 'or Rust NativePool on NTS PHP.',
            );
        }
    }

    public static function isAvailable(): bool
    {
        return (bool) PHP_ZTS && extension_loaded('parallel') && class_exists('parallel\\Runtime');
    }

    public function capabilities(): array
    {
        return [
            'engine' => 'ext-parallel',
            'true_threads' => true,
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
            throw new RuntimeException('ParallelThreadPool has been shut down.');
        }
        if (!class_exists($taskClass)) {
            throw new InvalidArgumentException("Parallel task class does not exist: {$taskClass}");
        }

        $this->ensureStarted();

        /** @var array<int|string, object> $futures */
        $futures = [];
        foreach ($payloads as $key => $payload) {
            $runtime = $this->runtimes[$this->cursor % count($this->runtimes)];
            $this->cursor++;
            $futures[$key] = $runtime->run(static function (string $class, mixed $data): mixed {
                $task = new $class();

                return $task($data);
            }, [$taskClass, $payload]);
        }

        $results = [];
        foreach ($futures as $key => $future) {
            $results[$key] = $future->value();
        }

        return $results;
    }

    public function shutdown(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        foreach ($this->runtimes as $runtime) {
            if (method_exists($runtime, 'close')) {
                $runtime->close();
            }
        }
        $this->runtimes = [];
    }

    private function ensureStarted(): void
    {
        if ($this->runtimes !== []) {
            return;
        }

        $runtimeClass = 'parallel\\Runtime';
        for ($i = 0; $i < $this->workers; $i++) {
            $this->runtimes[] = $this->bootstrap !== null
                ? new $runtimeClass($this->bootstrap)
                : new $runtimeClass();
        }
    }
}
