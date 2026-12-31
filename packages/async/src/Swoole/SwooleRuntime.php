<?php

declare(strict_types=1);

namespace Stride\Async\Swoole;

use InvalidArgumentException;
use Stride\Async\AsyncRuntime;
use Stride\Async\CancellationToken;
use Stride\Async\Concurrency\Channel;
use Stride\Async\Concurrency\Semaphore;
use Stride\Async\Concurrency\TaskGroup;
use Stride\Async\Context;
use Stride\Async\SyncRuntime;
use Stride\Async\TimeoutException;
use Throwable;

/**
 * Swoole/OpenSwoole coroutine runtime implementing Stride's AsyncRuntime contract.
 */
final class SwooleRuntime implements AsyncRuntime
{
    public function __construct(bool $enableHooks = true)
    {
        if ($enableHooks && SwooleCompat::isLoaded()) {
            SwooleCompat::enableHooks();
        }
    }

    public function isAsync(): bool
    {
        return true;
    }

    public function currentId(): int
    {
        return SwooleCompat::coroutineId();
    }

    public function defer(callable $callback): void
    {
        if (SwooleCompat::inCoroutine()) {
            SwooleCompat::defer($callback);

            return;
        }

        SyncRuntime::instance()->defer($callback);
    }

    public function sleep(float $seconds): void
    {
        if (SwooleCompat::inCoroutine()) {
            SwooleCompat::sleep($seconds);

            return;
        }

        SyncRuntime::instance()->sleep($seconds);
    }

    public function all(array $tasks): array
    {
        $group = new TaskGroup(failFast: true);
        foreach ($tasks as $key => $task) {
            $group->spawn(static fn (CancellationToken $_token): mixed => $task(), $key);
        }

        return $group->join();
    }

    public function race(array $tasks): mixed
    {
        if ($tasks === []) {
            throw new InvalidArgumentException('Async::race() requires at least one task.');
        }

        if (!SwooleCompat::inCoroutine()) {
            return SyncRuntime::instance()->race($tasks);
        }

        $channel = new Channel(count($tasks));
        $token = new CancellationToken();
        $parentContext = Context::inheritable();
        $spawned = 0;

        foreach ($tasks as $task) {
            $spawned++;
            $cid = SwooleCompat::createCoroutine(static function () use ($task, $token, $channel, $parentContext): void {
                try {
                    foreach ($parentContext as $ctxKey => $ctxValue) {
                        Context::set($ctxKey, $ctxValue);
                    }
                    Context::setLocal(CancellationToken::CONTEXT_KEY, $token);
                    $token->throwIfCancelled();
                    $value = $task();
                    $channel->push(['ok' => true, 'value' => $value]);
                } catch (Throwable $error) {
                    $channel->push(['ok' => false, 'error' => $error]);
                } finally {
                    Context::clear();
                }
            });
            if ($cid === false) {
                $spawned--;
            }
        }

        if ($spawned === 0) {
            $channel->close();

            return SyncRuntime::instance()->race($tasks);
        }

        $winner = $channel->pop();
        $token->cancel('race completed');
        $channel->close();

        if (!is_array($winner)) {
            throw new TimeoutException('Async::race() did not receive a result.');
        }
        if (!$winner['ok']) {
            throw $winner['error'];
        }

        return $winner['value'];
    }

    public function map(iterable $items, callable $fn, int $concurrency = 0): array
    {
        if ($concurrency < 0) {
            throw new InvalidArgumentException('Concurrency limit must be zero or greater.');
        }

        $semaphore = $concurrency > 0 ? new Semaphore($concurrency) : null;
        $group = new TaskGroup(failFast: true);

        foreach ($items as $key => $item) {
            $group->spawn(static function (CancellationToken $_token) use ($fn, $item, $key, $semaphore): mixed {
                if ($semaphore !== null) {
                    return $semaphore->run(static fn (): mixed => $fn($item, $key));
                }

                return $fn($item, $key);
            }, $key);
        }

        return $group->join();
    }

    public function timeout(float $seconds, callable $task): mixed
    {
        if ($seconds < 0.0) {
            throw new InvalidArgumentException('Timeout duration must be zero or greater.');
        }
        if ($seconds === 0.0) {
            return $task();
        }
        if (!SwooleCompat::inCoroutine()) {
            return SyncRuntime::instance()->timeout($seconds, $task);
        }

        $channel = new Channel(1);
        $token = new CancellationToken();
        $parentContext = Context::inheritable();

        $cid = SwooleCompat::createCoroutine(static function () use ($task, $token, $channel, $parentContext): void {
            try {
                foreach ($parentContext as $ctxKey => $ctxValue) {
                    Context::set($ctxKey, $ctxValue);
                }
                Context::setLocal(CancellationToken::CONTEXT_KEY, $token);
                $value = $task();
                $channel->push(['ok' => true, 'value' => $value]);
            } catch (Throwable $error) {
                $channel->push(['ok' => false, 'error' => $error]);
            } finally {
                Context::clear();
            }
        });

        if ($cid === false) {
            $channel->close();

            return SyncRuntime::instance()->timeout($seconds, $task);
        }

        $packet = $channel->pop($seconds);
        if ($packet === false && $channel->timedOut()) {
            $token->cancel('timeout');
            $channel->close();
            throw new TimeoutException(sprintf('Operation exceeded timeout of %.3fs.', $seconds));
        }

        $channel->close();
        if (!is_array($packet)) {
            throw new TimeoutException(sprintf('Operation exceeded timeout of %.3fs.', $seconds));
        }
        if (!$packet['ok']) {
            throw $packet['error'];
        }

        return $packet['value'];
    }

    public function spawn(callable $task): mixed
    {
        if (!SwooleCompat::inCoroutine()) {
            return $task();
        }

        $parentContext = Context::inheritable();

        return SwooleCompat::createCoroutine(static function () use ($task, $parentContext): void {
            try {
                foreach ($parentContext as $ctxKey => $ctxValue) {
                    Context::set($ctxKey, $ctxValue);
                }
                $task();
            } finally {
                Context::clear();
            }
        });
    }
}
