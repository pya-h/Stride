<?php

declare(strict_types=1);

namespace Stride\Async\Concurrency;

use InvalidArgumentException;
use Stride\Async\TimeoutException;

/**
 * Bounded concurrency limiter. Uses a lazy coroutine channel under Swoole so
 * waiting coroutines yield cleanly; outside a coroutine it tracks permits in-memory.
 */
final class Semaphore
{
    private ?Channel $permits = null;
    private int $available;

    public function __construct(private readonly int $limit)
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('Semaphore limit must be at least 1.');
        }

        $this->available = $limit;
    }

    public function limit(): int
    {
        return $this->limit;
    }

    public function available(): int
    {
        return $this->permits !== null ? $this->permits->length() : $this->available;
    }

    public function acquire(float $timeout = -1.0): bool
    {
        $channel = $this->channel();
        if ($channel !== null) {
            return $channel->pop($timeout) !== false;
        }

        if ($this->available <= 0) {
            return false;
        }

        $this->available--;

        return true;
    }

    public function release(): void
    {
        $channel = $this->channel();
        if ($channel !== null) {
            if (!$channel->isFull()) {
                $channel->push(true, 0.0);
            }

            return;
        }

        if ($this->available < $this->limit) {
            $this->available++;
        }
    }

    /**
     * @template T
     * @param callable(): T $task
     * @return T
     */
    public function run(callable $task, float $timeout = -1.0): mixed
    {
        if (!$this->acquire($timeout)) {
            throw new TimeoutException('Timed out waiting for semaphore permit.');
        }

        try {
            return $task();
        } finally {
            $this->release();
        }
    }

    private function channel(): ?Channel
    {
        if ($this->permits !== null) {
            return $this->permits;
        }

        if (!\Stride\Async\Swoole\SwooleCompat::inCoroutine()) {
            return null;
        }

        $channel = new Channel($this->limit);
        for ($i = 0; $i < $this->available; $i++) {
            $channel->push(true, 0.0);
        }
        $this->permits = $channel;

        return $this->permits;
    }
}
