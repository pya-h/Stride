<?php

declare(strict_types=1);

namespace Stride\Events;

use InvalidArgumentException;

final class EventBus
{
    /** @var array<class-string, list<array{listener: callable, priority: int}>> */
    private array $listeners = [];

    /** @var array<class-string, list<callable>> */
    private array $ordered = [];

    /** @var list<EventMiddleware> */
    private array $middleware;

    /** @var (\Closure(object): void)|null prebuilt middleware chain */
    private ?\Closure $pipeline = null;

    /**
     * @param array<class-string, list<callable|array{listener: callable, priority: int}>> $listeners
     * @param list<EventMiddleware> $middleware
     */
    public function __construct(array $listeners = [], array $middleware = [])
    {
        $this->middleware = array_values($middleware);
        if ($this->middleware !== []) {
            $next = function (object $_event): void {
                $this->dispatch($_event, $this->listenersFor($_event::class));
            };
            foreach (array_reverse($this->middleware) as $mw) {
                $previous = $next;
                $next = static function (object $_event) use ($mw, $previous): void {
                    $mw->handle($_event, $previous);
                };
            }
            $this->pipeline = $next;
        }
        foreach ($listeners as $event => $eventListeners) {
            foreach ($eventListeners as $listener) {
                if (is_array($listener) && array_key_exists('listener', $listener) && array_key_exists('priority', $listener)) {
                    $this->subscribe($event, $listener['listener'], $listener['priority']);

                    continue;
                }
                if (!is_callable($listener)) {
                    throw new InvalidArgumentException('Event listeners must be callable.');
                }
                $this->subscribe($event, $listener);
            }
        }
    }

    /**
     * @param class-string $event
     * @param callable $listener
     */
    public function subscribe(string $event, callable $listener, int $priority = 0): void
    {
        $this->listeners[$event][] = ['listener' => $listener, 'priority' => $priority];
        unset($this->ordered[$event]);
    }

    public function publish(object $event): void
    {
        $listeners = $this->listenersFor($event::class);
        if ($listeners === []) {
            return;
        }

        if ($this->pipeline === null) {
            $this->dispatch($event, $listeners);

            return;
        }

        ($this->pipeline)($event);
    }

    /** @param iterable<object> $events */
    public function publishAll(iterable $events): void
    {
        foreach ($events as $event) {
            $this->publish($event);
        }
    }

    /** @param list<callable> $listeners */
    private function dispatch(object $event, array $listeners): void
    {
        foreach ($listeners as $listener) {
            $listener($event);
            if ($event instanceof StoppableEvent && $event->isPropagationStopped()) {
                return;
            }
        }
    }

    /**
     * @param class-string $event
     * @return list<callable>
     */
    private function listenersFor(string $event): array
    {
        if (isset($this->ordered[$event])) {
            return $this->ordered[$event];
        }

        $entries = $this->listeners[$event] ?? [];
        usort($entries, static fn (array $left, array $right): int => $right['priority'] <=> $left['priority']);
        $listeners = array_values(array_column($entries, 'listener'));
        $this->ordered[$event] = $listeners;

        return $listeners;
    }
}
