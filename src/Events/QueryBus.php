<?php

declare(strict_types=1);

namespace Stride\Events;

use InvalidArgumentException;

final class QueryBus
{
    /** @var array<class-string, callable(object): mixed> */
    private array $handlers;

    /** @var list<QueryMiddleware> */
    private array $middleware;

    /**
     * @param array<class-string, callable(object): mixed> $handlers
     * @param list<QueryMiddleware> $middleware
     */
    public function __construct(array $handlers = [], array $middleware = [])
    {
        $this->handlers = $handlers;
        $this->middleware = array_values($middleware);
    }

    public function ask(object $query): mixed
    {
        $handler = $this->handlers[$query::class] ?? null;
        if ($handler === null) {
            throw new InvalidArgumentException('No query handler registered for ' . $query::class);
        }

        if ($this->middleware === []) {
            return $handler($query);
        }

        $next = static fn (): mixed => $handler($query);
        foreach (array_reverse($this->middleware) as $middleware) {
            $previous = $next;
            $next = static fn (): mixed => $middleware->handle($query, $previous);
        }

        return $next();
    }
}
