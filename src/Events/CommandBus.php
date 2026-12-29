<?php

declare(strict_types=1);

namespace Stride\Events;

use InvalidArgumentException;

final class CommandBus
{
    /** @var array<class-string, callable(object): mixed> */
    private array $handlers;

    /** @var list<CommandMiddleware> */
    private array $middleware;

    /**
     * @param array<class-string, callable(object): mixed> $handlers
     * @param list<CommandMiddleware> $middleware
     */
    public function __construct(array $handlers = [], array $middleware = [])
    {
        $this->handlers = $handlers;
        $this->middleware = array_values($middleware);
    }

    public function dispatch(object $command): mixed
    {
        $handler = $this->handlers[$command::class] ?? null;
        if ($handler === null) {
            throw new InvalidArgumentException('No command handler registered for ' . $command::class);
        }

        if ($this->middleware === []) {
            return $handler($command);
        }

        $next = static fn (): mixed => $handler($command);
        foreach (array_reverse($this->middleware) as $middleware) {
            $previous = $next;
            $next = static fn (): mixed => $middleware->handle($command, $previous);
        }

        return $next();
    }
}
