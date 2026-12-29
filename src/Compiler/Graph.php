<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class Graph
{
    public string $root = '';
    public string $appModule = '';
    public string $appNamespace = 'App\\';

    /** @var array<string, ModuleDefinition> */
    public array $modules = [];

    /** @var array<string, ServiceDefinition> */
    public array $services = [];

    /** @var array<class-string, class-string> */
    public array $bindings = [];

    /** @var list<RouteDefinition> */
    public array $routes = [];

    /** @var array<string, DtoDefinition> */
    public array $dtos = [];

    /** @var list<UrlDefinition> */
    public array $urls = [];

    /** @var list<string> */
    public array $globalMiddleware = [];

    public ?string $exceptionHandler = null;

    /** @var array<string, DiscoveredClass> */
    public array $discovered = [];

    /** @var array<class-string, list<array{listener: class-string, priority: int}>> */
    public array $eventListeners = [];

    /** @var array<class-string, class-string> */
    public array $commandHandlers = [];

    /** @var array<class-string, class-string> */
    public array $queryHandlers = [];

    /** @var array<string, mixed> */
    public array $config = [];

    public string $engine = 'auto';

    /** @var array<string, int> method + shape => route id */
    public array $shapes = [];
}
