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

    /** @var (\Closure(object): mixed)|null prebuilt middleware chain */
    private ?\Closure $pipeline = null;

    /**
     * @param array<class-string, callable(object): mixed> $handlers
     * @param list<QueryMiddleware> $middleware
     */
    public function __construct(array $handlers = [], array $middleware = [])
    {
        $this->handlers = $handlers;
        $this->middleware = array_values($middleware);
        if ($this->middleware !== []) {
            $next = function (object $query): mixed {
                $handler = $this->handlers[$query::class] ?? null;
                if ($handler === null) {
                    throw new InvalidArgumentException('No query handler registered for ' . $query::class);
                }

                return $handler($query);
            };
            foreach (array_reverse($this->middleware) as $mw) {
                $previous = $next;
                $next = static fn (object $query): mixed => $mw->handle($query, static fn (): mixed => $previous($query));
            }
            $this->pipeline = $next;
        }
    }

    public function ask(object $query): mixed
    {
        $handler = $this->handlers[$query::class] ?? null;
        if ($handler === null) {
            throw new InvalidArgumentException('No query handler registered for ' . $query::class);
        }

        if ($this->pipeline === null) {
            return $handler($query);
        }

        return ($this->pipeline)($query);
    }
}
