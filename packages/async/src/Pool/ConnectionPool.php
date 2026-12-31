<?php

declare(strict_types=1);

namespace Stride\Async\Pool;

use Closure;
use SplStack;
use Stride\Async\Concurrency\Channel;
use Stride\Async\Swoole\SwooleCompat;
use Throwable;

/**
 * Generic bounded connection pool with LIFO reuse, idle eviction, max-lifetime
 * rotation, health checks and non-blocking coroutine wait queues.
 *
 * Always construct or warm pools inside WorkerLifecycle::onWorkerStart() (post-fork)
 * so sockets are never shared across forked worker processes.
 *
 * @template T of object
 */
final class ConnectionPool
{
    private const MILLISECONDS_PER_SECOND = 1_000.0;
    private const NANOSECONDS_PER_SECOND = 1_000_000_000.0;

    /** @var SplStack<array{resource: T, lastUsedAt: float}> */
    private SplStack $idle;

    /** @var \WeakMap<object, float> */
    private \WeakMap $createdAt;

    /** @var Closure(): T */
    private readonly Closure $factory;

    /** @var (Closure(T): bool)|null */
    private readonly ?Closure $healthCheck;

    /** @var (Closure(T): void)|null */
    private readonly ?Closure $destructor;

    private ?Channel $waitersSignal = null;
    private int $active = 0;
    private int $creating = 0;
    private int $checking = 0;
    private int $waiters = 0;
    private int $created = 0;
    private int $discarded = 0;
    private bool $closed = false;

    /**
     * @param callable(): T $factory
     * @param (callable(T): bool)|null $healthCheck
     * @param (callable(T): void)|null $destructor
     */
    public function __construct(
        private readonly PoolConfig $config,
        callable $factory,
        ?callable $healthCheck = null,
        ?callable $destructor = null,
    ) {
        $this->idle = new SplStack();
        $this->createdAt = new \WeakMap();
        $this->factory = $factory instanceof Closure ? $factory : Closure::fromCallable($factory);
        $this->healthCheck = $healthCheck === null ? null : ($healthCheck instanceof Closure ? $healthCheck : Closure::fromCallable($healthCheck));
        $this->destructor = $destructor === null ? null : ($destructor instanceof Closure ? $destructor : Closure::fromCallable($destructor));
    }

    /** Pre-warms up to PoolConfig::$min connections (call post-fork in onWorkerStart). */
    public function warm(): void
    {
        if ($this->closed) {
            return;
        }

        while ($this->totalOpen() < $this->config->min) {
            $now = self::now();
            $this->creating++;
            try {
                $resource = ($this->factory)();
            } finally {
                $this->creating--;
            }
            $this->created++;
            $this->createdAt[$resource] = $now;
            $this->idle->push([
                'resource' => $resource,
                'lastUsedAt' => $now,
            ]);
        }
    }

    /**
     * Borrows a resource, runs `$work($resource)`, and guarantees release (or
     * discard on exception when `$discardOnError` is true).
     *
     * @template TResult
     * @param callable(T): TResult $work
     * @return TResult
     */
    public function withConnection(callable $work, bool $discardOnError = false): mixed
    {
        $resource = $this->borrow();
        $discard = false;

        try {
            return $work($resource);
        } catch (Throwable $error) {
            if ($discardOnError) {
                $discard = true;
            }
            throw $error;
        } finally {
            $this->release($resource, $discard);
        }
    }

    /** @return T */
    public function borrow(): object
    {
        if ($this->closed) {
            throw new PoolExhaustedException('Connection pool is closed.');
        }

        $deadline = self::now() + ($this->config->borrowTimeoutMs / self::MILLISECONDS_PER_SECOND);

        while (true) {
            $entry = $this->popHealthyIdle();
            if ($entry !== null) {
                $this->active++;

                return $entry;
            }

            if ($this->totalOpen() < $this->config->max) {
                // reserve the slot before factory() so concurrent coroutines cannot overshoot max
                $this->creating++;
                try {
                    $resource = ($this->factory)();
                    $this->created++;
                    $this->createdAt[$resource] = self::now();
                    $this->active++;

                    return $resource;
                } catch (Throwable $error) {
                    $this->notifyWaiter();
                    throw $error;
                } finally {
                    $this->creating--;
                }
            }

            $remaining = $deadline - self::now();
            if ($remaining <= 0.0 || !SwooleCompat::inCoroutine()) {
                throw new PoolExhaustedException(sprintf(
                    'Timed out acquiring connection from pool (max=%d, active=%d, waiters=%d).',
                    $this->config->max,
                    $this->active,
                    $this->waiters,
                ));
            }

            $signal = $this->signalChannel();
            $this->waiters++;
            try {
                $signal->pop($remaining);
            } finally {
                $this->waiters--;
            }

            if ($this->closed) {
                throw new PoolExhaustedException('Connection pool was closed while waiting.');
            }
        }
    }

    /** @param T $resource */
    public function release(object $resource, bool $discard = false): void
    {
        if ($this->active > 0) {
            $this->active--;
        }

        if ($discard || $this->closed) {
            $this->destroy($resource);
        } else {
            $now = self::now();
            $this->createdAt[$resource] ??= $now;
            $this->idle->push([
                'resource' => $resource,
                'lastUsedAt' => $now,
            ]);
        }

        $this->notifyWaiter();
    }

    /** @param T $resource */
    public function discard(object $resource): void
    {
        $this->release($resource, true);
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        while (!$this->idle->isEmpty()) {
            $entry = $this->idle->pop();
            $this->destroy($entry['resource']);
        }

        if ($this->waitersSignal !== null) {
            $this->waitersSignal->close();
            $this->waitersSignal = null;
        }
    }

    /** @return array{active: int, idle: int, waiters: int, created: int, discarded: int, max: int} */
    public function stats(): array
    {
        return [
            'active' => $this->active,
            'idle' => $this->idle->count(),
            'waiters' => $this->waiters,
            'created' => $this->created,
            'discarded' => $this->discarded,
            'max' => $this->config->max,
        ];
    }

    /** @return T|null */
    private function popHealthyIdle(): ?object
    {
        $now = self::now();
        while (!$this->idle->isEmpty()) {
            $entry = $this->idle->pop();
            $resource = $entry['resource'];

            $createdAt = $this->createdAt[$resource] ?? $entry['lastUsedAt'];
            $expiredIdle = $this->config->idleTimeoutSeconds > 0.0
                && ($now - $entry['lastUsedAt']) >= $this->config->idleTimeoutSeconds;
            $expiredLifetime = $this->config->maxLifetimeSeconds > 0.0
                && ($now - $createdAt) >= $this->config->maxLifetimeSeconds;

            if ($expiredIdle || $expiredLifetime) {
                $this->destroy($resource);
                continue;
            }

            if ($this->healthCheck !== null) {
                // keep the slot counted while a health check yields under coroutines
                $this->checking++;
                try {
                    $healthy = ($this->healthCheck)($resource);
                } finally {
                    $this->checking--;
                }
                if (!$healthy) {
                    $this->destroy($resource);
                    continue;
                }
            }

            return $resource;
        }

        return null;
    }

    /** @param T $resource */
    private function destroy(object $resource): void
    {
        $this->discarded++;
        if ($this->destructor !== null) {
            try {
                ($this->destructor)($resource);
            } catch (Throwable) {
                // ignore teardown errors while discarding broken/evicted resources
            }
        }
    }

    private function totalOpen(): int
    {
        return $this->active + $this->idle->count() + $this->creating + $this->checking;
    }

    private function signalChannel(): Channel
    {
        return $this->waitersSignal ??= new Channel($this->config->max);
    }

    private function notifyWaiter(): void
    {
        if ($this->waiters > 0 && $this->waitersSignal !== null && !$this->waitersSignal->isFull()) {
            $this->waitersSignal->push(true, 0.0);
        }
    }

    private static function now(): float
    {
        return hrtime(true) / self::NANOSECONDS_PER_SECOND;
    }
}
