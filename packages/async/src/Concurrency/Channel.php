<?php

declare(strict_types=1);

namespace Stride\Async\Concurrency;

use InvalidArgumentException;
use SplQueue;
use Stride\Async\Swoole\SwooleCompat;

/**
 * Bounded coroutine channel backed by Swoole/OpenSwoole Coroutine\Channel
 * inside a coroutine and an in-memory SplQueue fallback outside one.
 */
final class Channel
{
    private ?object $native = null;

    /** @var SplQueue<mixed> */
    private SplQueue $queue;

    private bool $closed = false;
    private bool $timedOut = false;

    public function __construct(private readonly int $capacity = 1)
    {
        if ($capacity < 1) {
            throw new InvalidArgumentException('Channel capacity must be at least 1.');
        }

        $this->queue = new SplQueue();
        if (SwooleCompat::inCoroutine()) {
            $class = SwooleCompat::channelClass();
            $this->native = new $class($capacity);
        }
    }

    public function capacity(): int
    {
        return $this->capacity;
    }

    public function push(mixed $value, float $timeout = -1.0): bool
    {
        $this->timedOut = false;

        if ($this->native !== null) {
            $ok = (bool) $this->native->push($value, $timeout);
            if (!$ok && SwooleCompat::isChannelTimeout($this->native)) {
                $this->timedOut = true;
            }

            return $ok;
        }

        if ($this->closed || $this->queue->count() >= $this->capacity) {
            return false;
        }

        $this->queue->enqueue($value);

        return true;
    }

    public function pop(float $timeout = -1.0): mixed
    {
        $this->timedOut = false;

        if ($this->native !== null) {
            $value = $this->native->pop($timeout);
            if ($value === false && SwooleCompat::isChannelTimeout($this->native)) {
                $this->timedOut = true;
            }

            return $value;
        }

        if ($this->queue->isEmpty()) {
            return false;
        }

        return $this->queue->dequeue();
    }

    public function timedOut(): bool
    {
        return $this->timedOut;
    }

    public function close(): void
    {
        $this->closed = true;
        if ($this->native !== null) {
            $this->native->close();
        }
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function length(): int
    {
        if ($this->native !== null) {
            return (int) $this->native->length();
        }

        return $this->queue->count();
    }

    public function isEmpty(): bool
    {
        return $this->length() === 0;
    }

    public function isFull(): bool
    {
        return $this->length() >= $this->capacity;
    }
}
