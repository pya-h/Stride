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

    /** @var (\Closure(object): mixed)|null prebuilt middleware chain */
    private ?\Closure $pipeline = null;

    /**
     * @param array<class-string, callable(object): mixed> $handlers
     * @param list<CommandMiddleware> $middleware
     */
    public function __construct(array $handlers = [], array $middleware = [])
    {
        $this->handlers = $handlers;
        $this->middleware = array_values($middleware);
        if ($this->middleware !== []) {
            $next = function (object $command): mixed {
                $handler = $this->handlers[$command::class] ?? null;
                if ($handler === null) {
                    throw new InvalidArgumentException('No command handler registered for ' . $command::class);
                }

                return $handler($command);
            };
            foreach (array_reverse($this->middleware) as $mw) {
                $previous = $next;
                $next = static fn (object $command): mixed => $mw->handle($command, static fn (): mixed => $previous($command));
            }
            $this->pipeline = $next;
        }
    }

    public function dispatch(object $command): mixed
    {
        $handler = $this->handlers[$command::class] ?? null;
        if ($handler === null) {
            throw new InvalidArgumentException('No command handler registered for ' . $command::class);
        }

        if ($this->pipeline === null) {
            return $handler($command);
        }

        return ($this->pipeline)($command);
    }
}
