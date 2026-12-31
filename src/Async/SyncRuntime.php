<?php

declare(strict_types=1);

namespace Stride\Async;

use InvalidArgumentException;
use Throwable;

/**
 * Default zero-overhead sequential AsyncRuntime for PHP-FPM, sync CLI and
 * synchronous native workers.
 */
final class SyncRuntime implements AsyncRuntime
{
    private const MICROSECONDS_PER_SECOND = 1_000_000;
    private const NANOSECONDS_PER_SECOND = 1_000_000_000.0;

    private static ?self $instance = null;

    /** @var list<callable(): mixed> */
    private static array $pendingDefers = [];

    private function __construct() {}

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function isAsync(): bool
    {
        return false;
    }

    public function currentId(): int
    {
        return 0;
    }

    public function defer(callable $callback): void
    {
        self::$pendingDefers[] = $callback;
    }

    public static function hasPendingDefers(): bool
    {
        return self::$pendingDefers !== [];
    }

    /**
     * Executes queued sync defers in LIFO order and clears the queue.
     * Re-throws the first failure after draining remaining callbacks.
     */
    public static function flushPendingDefers(): void
    {
        if (self::$pendingDefers === []) {
            return;
        }

        $firstError = null;
        // loop until empty so defers registered inside another defer also run LIFO
        while (self::$pendingDefers !== []) {
            $defers = self::$pendingDefers;
            self::$pendingDefers = [];

            for ($i = count($defers) - 1; $i >= 0; $i--) {
                try {
                    ($defers[$i])();
                } catch (Throwable $error) {
                    $firstError ??= $error;
                }
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }

    public function sleep(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        usleep((int) round($seconds * self::MICROSECONDS_PER_SECOND));
    }

    public function all(array $tasks): array
    {
        $results = [];
        foreach ($tasks as $key => $task) {
            $results[$key] = $task();
        }

        return $results;
    }

    public function race(array $tasks): mixed
    {
        if ($tasks === []) {
            throw new InvalidArgumentException('Async::race() requires at least one task.');
        }

        $first = reset($tasks);

        return $first();
    }

    public function map(iterable $items, callable $fn, int $concurrency = 0): array
    {
        if ($concurrency < 0) {
            throw new InvalidArgumentException('Concurrency limit must be zero or greater.');
        }

        $results = [];
        foreach ($items as $key => $item) {
            $results[$key] = $fn($item, $key);
        }

        return $results;
    }

    public function timeout(float $seconds, callable $task): mixed
    {
        if ($seconds < 0.0) {
            throw new InvalidArgumentException('Timeout duration must be zero or greater.');
        }

        if ($seconds === 0.0) {
            return $task();
        }

        $startedNs = hrtime(true);
        $result = $task();
        $elapsedSeconds = (hrtime(true) - $startedNs) / self::NANOSECONDS_PER_SECOND;
        if ($elapsedSeconds > $seconds) {
            throw new TimeoutException(sprintf(
                'Operation exceeded timeout of %.3fs (elapsed %.3fs).',
                $seconds,
                $elapsedSeconds,
            ));
        }

        return $result;
    }

    public function spawn(callable $task): mixed
    {
        return $task();
    }
}
