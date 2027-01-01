<?php

declare(strict_types=1);

namespace Stride\AsyncFiber;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use InvalidArgumentException;
use Stride\Async\AsyncRuntime;
use Stride\Async\CancellationToken;
use Stride\Async\Context;
use Stride\Async\SyncRuntime;
use Stride\Async\TimeoutException;
use Throwable;

final class FiberRuntime implements AsyncRuntime
{
    /** @var \WeakMap<object, int>|null */
    private static ?\WeakMap $fiberIds = null;
    private static int $nextFiberId = 1;

    /** @var array<int, list<callable(): mixed>> */
    private array $defers = [];

    public function isAsync(): bool
    {
        return true;
    }

    public function currentId(): int
    {
        $fiber = \Fiber::getCurrent();
        if ($fiber === null) {
            return 0;
        }

        self::$fiberIds ??= new \WeakMap();
        if (!isset(self::$fiberIds[$fiber])) {
            self::$fiberIds[$fiber] = self::$nextFiberId++;
        }

        return self::$fiberIds[$fiber];
    }

    public function defer(callable $callback): void
    {
        $id = $this->currentId();
        if ($id === 0) {
            SyncRuntime::instance()->defer($callback);

            return;
        }

        $this->defers[$id][] = $callback;
    }

    public function sleep(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        if (\Fiber::getCurrent() === null) {
            SyncRuntime::instance()->sleep($seconds);

            return;
        }

        \Amp\delay($seconds);
    }

    public function all(array $tasks): array
    {
        if (\Fiber::getCurrent() === null) {
            return SyncRuntime::instance()->all($tasks);
        }

        $parentContext = Context::inheritable();
        $scopeToken = CancellationToken::current()?->child() ?? new CancellationToken();
        $futures = [];

        foreach ($tasks as $key => $task) {
            $childToken = $scopeToken->child();
            $futures[$key] = \Amp\async(function () use ($task, $childToken, $scopeToken, $parentContext): array {
                try {
                    return ['ok' => true, 'value' => $this->runTask($task, $childToken, $parentContext)];
                } catch (Throwable $error) {
                    $scopeToken->cancel('a sibling task failed');

                    return ['ok' => false, 'error' => $error];
                }
            });
        }

        $results = [];
        $firstError = null;
        foreach ($futures as $key => $future) {
            $result = $future->await();
            if ($result['ok']) {
                $results[$key] = $result['value'];
            } else {
                $firstError ??= $result['error'];
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }

        return $results;
    }

    public function race(array $tasks): mixed
    {
        if ($tasks === []) {
            throw new InvalidArgumentException('Async::race() requires at least one task.');
        }
        if (\Fiber::getCurrent() === null) {
            return SyncRuntime::instance()->race($tasks);
        }

        $parentContext = Context::inheritable();
        $scopeToken = CancellationToken::current()?->child() ?? new CancellationToken();
        $winner = new \Amp\DeferredFuture();
        $won = false;

        foreach ($tasks as $task) {
            $childToken = $scopeToken->child();
            \Amp\async(function () use ($task, $childToken, $scopeToken, $parentContext, $winner, &$won): void {
                try {
                    $value = $this->runTask($task, $childToken, $parentContext);
                    if (!$won) {
                        $won = true;
                        $winner->complete($value);
                        $scopeToken->cancel('race completed');
                    }
                } catch (Throwable $error) {
                    if (!$won) {
                        $won = true;
                        $winner->error($error);
                        $scopeToken->cancel('race task failed');
                    }
                }
            });
        }

        return $winner->getFuture()->await();
    }

    public function map(iterable $items, callable $fn, int $concurrency = 0): array
    {
        if ($concurrency < 0) {
            throw new InvalidArgumentException('Concurrency limit must be zero or greater.');
        }
        if (\Fiber::getCurrent() === null) {
            return SyncRuntime::instance()->map($items, $fn, $concurrency);
        }

        $entries = [];
        foreach ($items as $key => $item) {
            $entries[] = [$key, $item];
        }
        if ($entries === []) {
            return [];
        }

        $limit = $concurrency > 0 ? $concurrency : count($entries);
        $results = [];
        foreach (array_chunk($entries, $limit) as $batch) {
            $tasks = [];
            foreach ($batch as [$key, $item]) {
                $tasks[$key] = static fn (): mixed => $fn($item, $key);
            }
            foreach ($this->all($tasks) as $key => $result) {
                $results[$key] = $result;
            }
        }

        return $results;
    }

    public function timeout(float $seconds, callable $task): mixed
    {
        if ($seconds < 0.0) {
            throw new InvalidArgumentException('Timeout duration must be zero or greater.');
        }
        if ($seconds === 0.0 || \Fiber::getCurrent() === null) {
            return SyncRuntime::instance()->timeout($seconds, $task);
        }

        $parentContext = Context::inheritable();
        $token = CancellationToken::current()?->child() ?? new CancellationToken();
        $timeout = new TimeoutCancellation($seconds);
        $future = \Amp\async(fn (): mixed => $this->runTask($task, $token, $parentContext));

        try {
            return $future->await($timeout);
        } catch (CancelledException $error) {
            if (!$timeout->isRequested()) {
                throw $error;
            }
            $token->cancel('timeout');
            throw new TimeoutException(sprintf('Operation exceeded timeout of %.3fs.', $seconds), 0, $error);
        }
    }

    public function spawn(callable $task): mixed
    {
        if (\Fiber::getCurrent() === null) {
            return $task();
        }

        $parentContext = Context::inheritable();
        $token = CancellationToken::current()?->child() ?? new CancellationToken();

        return \Amp\async(fn (): mixed => $this->runTask($task, $token, $parentContext));
    }

    /**
     * Runs one request in a Fiber scope, inheriting non-local parent context.
     *
     * @param callable(): mixed $task
     * @return mixed
     */
    public function runInScope(callable $task): mixed
    {
        $parentContext = Context::inheritable();
        $token = CancellationToken::current()?->child() ?? new CancellationToken();

        return $this->runTask($task, $token, $parentContext);
    }

    /**
     * @param callable(): mixed $task
     * @param array<string, mixed> $parentContext
     * @return mixed
     */
    private function runTask(callable $task, CancellationToken $token, array $parentContext): mixed
    {
        $id = $this->currentId();
        foreach ($parentContext as $key => $value) {
            Context::set($key, $value);
        }
        Context::setLocal(CancellationToken::CONTEXT_KEY, $token);

        $result = null;
        $firstError = null;
        try {
            $token->throwIfCancelled();
            $result = $task();
        } catch (Throwable $error) {
            $firstError = $error;
        }

        try {
            $this->runDefers($id);
        } catch (Throwable $error) {
            $firstError ??= $error;
        } finally {
            Context::clear($id);
        }

        if ($firstError !== null) {
            throw $firstError;
        }

        return $result;
    }

    private function runDefers(int $id): void
    {
        $firstError = null;
        while (($callbacks = $this->defers[$id] ?? []) !== []) {
            unset($this->defers[$id]);
            for ($index = count($callbacks) - 1; $index >= 0; $index--) {
                try {
                    $callbacks[$index]();
                } catch (Throwable $error) {
                    $firstError ??= $error;
                }
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }
    }
}
