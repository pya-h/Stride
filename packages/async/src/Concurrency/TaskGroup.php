<?php

declare(strict_types=1);

namespace Stride\Async\Concurrency;

use Stride\Async\AggregateAsyncException;
use Stride\Async\CancellationToken;
use Stride\Async\Context;
use Stride\Async\Swoole\SwooleCompat;
use Throwable;

/**
 * Structured concurrency scope: every spawned task is joined before join()
 * returns or throws so no orphan coroutines outlive the scope.
 */
final class TaskGroup
{
    private readonly CancellationToken $token;

    /** @var array<int|string, callable(CancellationToken): mixed> */
    private array $tasks = [];

    private int $nextIndex = 0;

    public function __construct(
        private readonly bool $failFast = true,
        ?CancellationToken $parent = null,
    ) {
        $this->token = $parent !== null ? $parent->child() : new CancellationToken();
    }

    public function token(): CancellationToken
    {
        return $this->token;
    }

    /**
     * @param callable(CancellationToken): mixed $task
     */
    public function spawn(callable $task, int|string|null $key = null): void
    {
        $slot = $key ?? $this->nextIndex++;
        $this->tasks[$slot] = $task;
    }

    /**
     * Runs a scoped block and guarantees all spawned tasks join on exit.
     *
     * @param callable(self): mixed $scope
     * @return array<int|string, mixed>
     */
    public static function run(callable $scope, bool $failFast = true, ?CancellationToken $parent = null): array
    {
        $group = new self($failFast, $parent);
        try {
            $scope($group);
        } catch (Throwable $error) {
            $group->token->cancel($error->getMessage());
            try {
                $group->join();
            } catch (Throwable) {
                // keep the original scope failure instead of masking it with cancellation noise
            }
            throw $error;
        }

        return $group->join();
    }

    /** @return array<int|string, mixed> */
    public function join(): array
    {
        if ($this->tasks === []) {
            return [];
        }

        $tasks = $this->tasks;
        $this->tasks = [];

        if (SwooleCompat::inCoroutine()) {
            return $this->joinConcurrent($tasks);
        }

        return $this->joinSequential($tasks);
    }

    /**
     * @param array<int|string, callable(CancellationToken): mixed> $tasks
     * @return array<int|string, mixed>
     */
    private function joinConcurrent(array $tasks): array
    {
        $channel = new Channel(count($tasks));
        $parentContext = Context::inheritable();
        $pending = 0;
        $results = array_fill_keys(array_keys($tasks), null);
        $errors = [];

        foreach ($tasks as $key => $task) {
            $pending++;
            $token = $this->token;
            $failFast = $this->failFast;
            $cid = SwooleCompat::createCoroutine(static function () use ($key, $task, $token, $failFast, $channel, $parentContext): void {
                try {
                    foreach ($parentContext as $ctxKey => $ctxValue) {
                        Context::set($ctxKey, $ctxValue);
                    }
                    $token->throwIfCancelled();
                    $value = $task($token);
                    $channel->push(['ok' => true, 'key' => $key, 'value' => $value]);
                } catch (Throwable $error) {
                    if ($failFast) {
                        $token->cancel($error->getMessage());
                    }
                    $channel->push(['ok' => false, 'key' => $key, 'error' => $error]);
                } finally {
                    Context::clear();
                }
            });

            if ($cid === false) {
                $pending--;
                try {
                    $token->throwIfCancelled();
                    $results[$key] = $task($token);
                } catch (Throwable $error) {
                    if ($this->failFast) {
                        $this->token->cancel($error->getMessage());
                    }
                    $errors[$key] = $error;
                }
            }
        }

        while ($pending > 0) {
            $packet = $channel->pop();
            $pending--;
            if (!is_array($packet)) {
                continue;
            }
            $key = $packet['key'];
            if ($packet['ok']) {
                $results[$key] = $packet['value'];
            } else {
                $errors[$key] = $packet['error'];
            }
        }
        $channel->close();

        self::throwIfErrors($errors);

        return $results;
    }

    /**
     * @param array<int|string, callable(CancellationToken): mixed> $tasks
     * @return array<int|string, mixed>
     */
    private function joinSequential(array $tasks): array
    {
        $results = [];
        $errors = [];

        foreach ($tasks as $key => $task) {
            try {
                $this->token->throwIfCancelled();
                $results[$key] = $task($this->token);
            } catch (Throwable $error) {
                $errors[$key] = $error;
                if ($this->failFast) {
                    $this->token->cancel($error->getMessage());
                    break;
                }
            }
        }

        self::throwIfErrors($errors);

        return $results;
    }

    /** @param array<int|string, Throwable> $errors */
    private static function throwIfErrors(array $errors): void
    {
        if ($errors === []) {
            return;
        }
        if (count($errors) === 1) {
            throw reset($errors);
        }

        throw new AggregateAsyncException($errors);
    }
}
