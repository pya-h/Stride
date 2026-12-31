<?php

declare(strict_types=1);

namespace Stride\Compiler;

use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;
use Stride\Attributes\Body;
use Stride\Attributes\Cache;
use Stride\Attributes\Command;
use Stride\Attributes\CommandHandler;
use Stride\Attributes\Controller;
use Stride\Attributes\Delete;
use Stride\Attributes\Deprecated;
use Stride\Attributes\Event;
use Stride\Attributes\Every;
use Stride\Attributes\Get;
use Stride\Attributes\Header;
use Stride\Attributes\Listener;
use Stride\Attributes\Middleware;
use Stride\Attributes\Module;
use Stride\Attributes\Name;
use Stride\Attributes\Optional;
use Stride\Attributes\Patch;
use Stride\Attributes\Post;
use Stride\Attributes\Provider;
use Stride\Attributes\Put;
use Stride\Attributes\Query;
use Stride\Attributes\QueryHandler;
use Stride\Attributes\Response;
use Stride\Attributes\Returns;
use Stride\Attributes\RouteVerb;
use Stride\Attributes\Throws;
use Stride\Attributes\Version;
use Stride\Http\ExceptionHandler;
use Stride\Http\MiddlewareInterface;
use Stride\Http\RequestLifecycle;
use Stride\Scheduler\ScheduleExpression;
use Stride\Scheduler\ScheduleRunContext;
use Stride\Validation\Attributes\Email;
use Stride\Validation\Attributes\In;
use Stride\Validation\Attributes\Max;
use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\Min;
use Stride\Validation\Attributes\MinLength;
use Stride\Validation\Attributes\Nullable;
use Stride\Validation\Attributes\Regex;
use Stride\Version\Version as FrameworkVersion;
use Throwable;

final class Compiler
{
    private Diagnostics $diagnostics;
    private Graph $graph;
    private ProjectAutoloader $autoloader;

    /** @var array<string, mixed> */
    private array $config;

    /** @var array<string, string> provider class => module class */
    private array $providerOwners = [];

    /** @var array<string, bool> */
    private array $loadingModules = [];

    /** @var array<string, bool> */
    private array $loadingServices = [];

    /** @var list<string> */
    private array $servicePath = [];

    /** @var array<string, bool> */
    private array $resolvedServices = [];

    /** @var array<string, string> route name => file:line */
    private array $routeNames = [];

    /** @var array<string, list<array{line: int, class: string}>> */
    private array $thrownExceptions = [];

    /** @var array<string, RouteDefinition> method + shape => route */
    private array $routeShapes = [];

    /** @var array<string, string> root-relative path => contents from generators */
    private array $generatedArtifacts = [];

    /** @var list<string> root-relative paths written by generators on a previous build */
    private array $previousGeneratedArtifacts = [];

    /** @param array<string, mixed> $config */
    public function __construct(private readonly string $root, array $config = [])
    {
        $this->config = $this->mergeConfig($config);
    }

    public function compile(): CompilationResult
    {
        $this->diagnostics = new Diagnostics();
        $this->graph = new Graph();
        $this->providerOwners = [];
        $this->loadingModules = [];
        $this->loadingServices = [];
        $this->servicePath = [];
        $this->resolvedServices = [];
        $this->routeNames = [];
        $this->routeShapes = [];
        $this->thrownExceptions = [];
        $this->generatedArtifacts = [];
        $this->previousGeneratedArtifacts = GeneratedArtifacts::load($this->root);
        $this->graph->root = rtrim($this->root, '/');
        $this->graph->config = $this->config;
        $this->graph->appNamespace = (string) ($this->config['namespace'] ?? 'App\\');
        $this->graph->engine = (string) ($this->config['engine'] ?? 'auto');
        if (!str_ends_with($this->graph->appNamespace, '\\')) {
            $this->graph->appNamespace .= '\\';
        }

        $this->autoloader = new ProjectAutoloader($this->graph->root, $this->config);
        $this->autoloader->register();

        $previousGeneratedFiles = [];
        foreach ($this->previousGeneratedArtifacts as $path) {
            $real = realpath(rtrim($this->root, '/') . '/' . $path);
            if (is_string($real)) {
                $previousGeneratedFiles[$real] = true;
            }
        }

        $discovery = new Discovery();
        $discovered = $discovery->scan(
            $this->autoloader->paths($this->config),
            rtrim($this->root, '/') . '/.stride/graph.json',
            FrameworkVersion::VERSION,
            $this->graph->root,
        );
        foreach ($discovered as $class) {
            $real = realpath($class->file);
            if ($real !== false && isset($previousGeneratedFiles[$real])) {
                // Output of a previous compile: it is regenerated, not an
                // input. Excluding it here keeps PSR-4 validation, discovery
                // and the graph stable across builds.
                continue;
            }
            $this->graph->discovered[$class->class] = $class;
            if ($class->kind === 'trait') {
                continue;
            }
            $expected = $this->autoloader->expectedFile($class->class);
            if ($expected !== null && realpath($expected) !== realpath($class->file)) {
                $this->diagnostics->error(
                    'class ' . $class->class . ' does not match its PSR-4 path',
                    $class->file,
                    $class->line,
                    'expected ' . $expected,
                );
            }
            if (!$this->classExists($class->class)) {
                $this->diagnostics->error(
                    'discovered class cannot be autoloaded: ' . $class->class,
                    $class->file,
                    $class->line,
                    'check the PSR-4 mapping in composer.json',
                );
            }
        }

        $appModule = $this->config['app_module'] ?? $this->inferAppModule();
        if (!is_string($appModule) || $appModule === '') {
            $this->diagnostics->error(
                'no application module found',
                null,
                null,
                "set 'app_module' in config/app.php or add a #[Module] class",
            );

            return $this->result();
        }
        $this->graph->appModule = $appModule;

        $this->loadModule($appModule);
        $this->buildServices();
        $this->discoverEventHandlers();
        $this->discoverRoutes();
        $this->checkControllerRegistration();
        $this->inferBindings();
        $this->bindHandlers();
        $this->materializeProviders();
        $this->applyAutoLazy();
        $this->resolveAllServices();
        $this->discoverScheduledMethods();
        $this->validateParallelTasks();
        $this->buildUrls();
        $this->checkUrlCalls();
        $this->sortRoutes();
        $this->runGenerators();

        return $this->result();
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function mergeConfig(array $config): array
    {
        $defaults = [
            'app_module' => null,
            'namespace' => 'App\\',
            'paths' => ['app'],
            'prefix' => '',
            'engine' => 'auto',
            'middleware' => [],
            'exception_handler' => null,
            'inference' => [
                'parameters' => true,
                'bindings' => true,
                // retained for backwards compatibility; provider closure
                // inference is always enabled and does not scan unused classes
                'auto_register' => false,
                'convention_routing' => false,
            ],
            'providers' => [
                'auto_lazy' => false,
                'lazy_proxy' => false,
            ],
        ];

        foreach ($config as $key => $value) {
            if (is_array($value) && isset($defaults[$key]) && is_array($defaults[$key])) {
                $defaults[$key] = array_replace_recursive($defaults[$key], $value);
                continue;
            }
            $defaults[$key] = $value;
        }

        return $defaults;
    }

    private function inferAppModule(): ?string
    {
        $modules = [];
        $imported = [];
        foreach ($this->graph->discovered as $class) {
            if (!$this->classExists($class->class)) {
                continue;
            }
            $reflection = new ReflectionClass($class->class);
            $attribute = $this->attribute($reflection, Module::class);
            if ($attribute === null) {
                continue;
            }
            $modules[] = $class->class;
            foreach ($attribute->imports as $import) {
                $imported[$import] = true;
            }
        }

        $candidates = array_values(array_filter($modules, static fn (string $class): bool => !isset($imported[$class])));
        foreach ($candidates as $candidate) {
            if (TypeName::short($candidate) === 'AppModule') {
                return $candidate;
            }
        }

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    private function loadModule(string $class): void
    {
        if (isset($this->graph->modules[$class])) {
            return;
        }
        if (isset($this->loadingModules[$class])) {
            $this->diagnostics->error('module import cycle: ' . $class, null, null, 'remove the cycle from #[Module(imports: ...)]');

            return;
        }
        if (!$this->classExists($class)) {
            $this->diagnostics->error('module class does not exist: ' . $class);

            return;
        }

        $this->loadingModules[$class] = true;
        try {
            $reflection = new ReflectionClass($class);
            $attribute = $this->attribute($reflection, Module::class);
            if (!$attribute instanceof Module) {
                $this->diagnostics->error(
                    'application module is missing #[Module]: ' . $class,
                    $reflection->getFileName() ?: null,
                    $reflection->getStartLine() ?: null,
                );

                return;
            }

            foreach ($attribute->imports as $import) {
                $this->loadModule($import);
            }

            if (count($attribute->controllers) !== count(array_unique($attribute->controllers))) {
                $this->diagnostics->error('module lists a controller more than once: ' . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
            }
            if (count($attribute->providers) !== count(array_unique($attribute->providers))) {
                $this->diagnostics->error('module lists a provider more than once: ' . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
            }

            foreach ($attribute->controllers as $controller) {
                if (!$this->classExists($controller)) {
                    $this->diagnostics->error('controller class does not exist: ' . $controller, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);

                    continue;
                }
                $controllerReflection = new ReflectionClass($controller);
                if ($this->attribute($controllerReflection, Controller::class) === null) {
                    $this->diagnostics->error('class listed as a controller is missing #[Controller]: ' . $controller, $controllerReflection->getFileName() ?: null, $controllerReflection->getStartLine() ?: null);
                }
            }

            foreach (array_keys($attribute->bindings) as $interface) {
                if (!$this->classExists($interface) && !interface_exists($interface)) {
                    $this->diagnostics->error('binding target interface does not exist: ' . $interface, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
                }
            }
            foreach ($attribute->bindings as $implementation) {
                if (!$this->classExists($implementation)) {
                    $this->diagnostics->error('binding implementation does not exist: ' . $implementation, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
                }
            }
            foreach ($attribute->exports as $export) {
                if (!$this->classExists($export)) {
                    $this->diagnostics->error('exported class does not exist: ' . $export, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
                }
            }

            $this->graph->modules[$class] = new ModuleDefinition(
                class: $class,
                imports: array_values($attribute->imports),
                controllers: array_values($attribute->controllers),
                providers: array_values($attribute->providers),
                bindings: $attribute->bindings,
                exports: array_values($attribute->exports),
                file: $reflection->getFileName() ?: null,
                line: $reflection->getStartLine() ?: null,
            );
        } finally {
            unset($this->loadingModules[$class]);
        }
    }

    private function buildServices(): void
    {
        ksort($this->graph->modules);
        foreach ($this->graph->modules as $moduleClass => $module) {
            foreach ($module->providers as $provider) {
                $this->addService($provider, $moduleClass, 'provider');
            }
            // exports are explicit metadata too: an exported class is a
            // provider owned by the module that exports it
            foreach ($module->exports as $export) {
                if ($this->classExists($export) && !isset($this->graph->services[$export])) {
                    $this->addService($export, $moduleClass, 'provider');
                }
            }

            foreach ($module->controllers as $controller) {
                $this->addService($controller, $moduleClass, 'controller');
            }
        }

        foreach ((array) ($this->config['middleware'] ?? []) as $middleware) {
            if (!is_string($middleware)) {
                $this->diagnostics->error('global middleware entries must be class strings');
                continue;
            }
            $this->addService($middleware, $this->graph->appModule, 'middleware');
            $this->graph->globalMiddleware[] = $middleware;
        }

        $exceptionHandler = $this->config['exception_handler'] ?? null;
        if (is_string($exceptionHandler) && $exceptionHandler !== '') {
            $this->addService($exceptionHandler, $this->graph->appModule, 'exception_handler');
            $this->graph->exceptionHandler = $exceptionHandler;
        }
    }

    private function discoverEventHandlers(): void
    {
        foreach (array_keys($this->graph->discovered) as $class) {
            if (!$this->classExists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            $listener = $this->attribute($reflection, Listener::class);
            if ($listener instanceof Listener) {
                $this->registerListener($reflection, $listener);
            }

            $commandHandler = $this->attribute($reflection, CommandHandler::class);
            if ($commandHandler instanceof CommandHandler) {
                $this->registerCommandHandler($reflection, $commandHandler);
            }

            $queryHandler = $this->attribute($reflection, QueryHandler::class);
            if ($queryHandler instanceof QueryHandler) {
                $this->registerQueryHandler($reflection, $queryHandler);
            }
        }

        $this->connectBusServices();
    }

    private function discoverScheduledMethods(): void
    {
        foreach (array_keys($this->graph->discovered) as $class) {
            if (!$this->classExists($class)) {
                continue;
            }
            $reflection = new ReflectionClass($class);
            if ($reflection->isInterface() || $reflection->isTrait()) {
                continue;
            }

            foreach ($reflection->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                $attribute = $this->attribute($method, Every::class);
                if (!$attribute instanceof Every) {
                    continue;
                }

                $service = $this->graph->services[$class] ?? null;
                $file = $method->getFileName() ?: $reflection->getFileName() ?: null;
                $line = $method->getStartLine() ?: $reflection->getStartLine() ?: null;
                if ($service === null || $service->kind !== 'provider') {
                    $this->diagnostics->error(
                        '#[Every] method must belong to a registered provider: ' . $class . '::' . $method->getName(),
                        $file,
                        $line,
                        'register the provider in a module and do not schedule controllers or middleware',
                    );

                    continue;
                }
                if (!$service->isWorker()) {
                    $this->diagnostics->error(
                        'request-scoped providers cannot contain #[Every] methods: ' . $class . '::' . $method->getName(),
                        $file,
                        $line,
                        'use a worker-scoped provider and establish an explicit request or unit-of-work boundary',
                    );

                    continue;
                }
                if ($method->isConstructor() || $method->isDestructor() || str_starts_with($method->getName(), '__')) {
                    $this->diagnostics->error(
                        '#[Every] cannot target constructors, destructors, or magic methods: ' . $class . '::' . $method->getName(),
                        $file,
                        $line,
                    );

                    continue;
                }
                if (!$method->isPublic() || $method->isStatic() || $method->returnsReference()) {
                    $this->diagnostics->error(
                        '#[Every] methods must be public instance methods: ' . $class . '::' . $method->getName(),
                        $file,
                        $line,
                    );

                    continue;
                }
                $returnType = $method->getReturnType();
                if (!$returnType instanceof ReflectionNamedType || $returnType->getName() !== 'void') {
                    $this->diagnostics->error(
                        '#[Every] methods must declare a void return type: ' . $class . '::' . $method->getName(),
                        $file,
                        $line,
                    );

                    continue;
                }

                $parameters = $method->getParameters();
                $acceptsContext = false;
                if (count($parameters) > 1) {
                    $this->diagnostics->error(
                        '#[Every] methods may accept no parameters or one ScheduleRunContext: ' . $class . '::' . $method->getName(),
                        $file,
                        $line,
                    );

                    continue;
                }
                if (count($parameters) === 1) {
                    $parameter = $parameters[0];
                    $parameterType = $parameter->getType();
                    if (!$parameterType instanceof ReflectionNamedType
                        || $parameterType->getName() !== ScheduleRunContext::class
                        || $parameterType->allowsNull()
                        || $parameter->isVariadic()
                        || $parameter->isPassedByReference()) {
                        $this->diagnostics->error(
                            '#[Every] methods may accept only a ScheduleRunContext parameter: ' . $class . '::' . $method->getName(),
                            $file,
                            $line,
                        );

                        continue;
                    }
                    $acceptsContext = true;
                }

                try {
                    ScheduleExpression::parse($attribute->expression);
                } catch (\InvalidArgumentException $error) {
                    $this->diagnostics->error(
                        'invalid #[Every] expression on ' . $class . '::' . $method->getName() . ': ' . $error->getMessage(),
                        $file,
                        $line,
                    );

                    continue;
                }

                $this->graph->scheduledMethods[] = new ScheduledMethodDefinition(
                    provider: $class,
                    method: $method->getName(),
                    expression: $attribute->expression,
                    acceptsContext: $acceptsContext,
                    file: $file,
                    line: $line,
                );
            }
        }

        usort(
            $this->graph->scheduledMethods,
            static fn (ScheduledMethodDefinition $a, ScheduledMethodDefinition $b): int => $a->id() <=> $b->id(),
        );
    }

    /** @param ReflectionClass<object> $listenerClass */
    private function registerListener(ReflectionClass $listenerClass, Listener $attribute): void
    {
        $event = $attribute->event;
        if ($this->eventReflection($event, $listenerClass) === null || !$this->validateHandlerSignature($listenerClass, $event)) {
            return;
        }

        $service = $this->addService($listenerClass->getName(), $this->graph->appModule, 'provider');
        if ($service !== null && (!$service->isWorker() || $service->lazy)) {
            $this->diagnostics->error(
                'event listener must be an eager worker-scoped provider: ' . $listenerClass->getName(),
                $listenerClass->getFileName() ?: null,
                $listenerClass->getStartLine() ?: null,
            );

            return;
        }
        $this->graph->eventListeners[$event][] = [
            'listener' => $listenerClass->getName(),
            'priority' => $attribute->priority,
        ];
    }

    /** @param ReflectionClass<object> $handlerClass */
    private function registerCommandHandler(ReflectionClass $handlerClass, CommandHandler $attribute): void
    {
        $command = $attribute->command;
        if (!$this->messageReflection($command, Command::class, $handlerClass, 'command')
            || !$this->validateHandlerSignature($handlerClass, $command)) {
            return;
        }
        if (isset($this->graph->commandHandlers[$command])) {
            $this->diagnostics->error(
                'command has more than one handler: ' . $command,
                $handlerClass->getFileName() ?: null,
                $handlerClass->getStartLine() ?: null,
            );

            return;
        }

        $service = $this->addService($handlerClass->getName(), $this->graph->appModule, 'provider');
        if ($service !== null && (!$service->isWorker() || $service->lazy)) {
            $this->diagnostics->error(
                'command handler must be an eager worker-scoped provider: ' . $handlerClass->getName(),
                $handlerClass->getFileName() ?: null,
                $handlerClass->getStartLine() ?: null,
            );

            return;
        }
        $this->graph->commandHandlers[$command] = $handlerClass->getName();
    }

    /** @param ReflectionClass<object> $handlerClass */
    private function registerQueryHandler(ReflectionClass $handlerClass, QueryHandler $attribute): void
    {
        $query = $attribute->query;
        if (!$this->messageReflection($query, Query::class, $handlerClass, 'query')
            || !$this->validateHandlerSignature($handlerClass, $query)) {
            return;
        }
        if (isset($this->graph->queryHandlers[$query])) {
            $this->diagnostics->error(
                'query has more than one handler: ' . $query,
                $handlerClass->getFileName() ?: null,
                $handlerClass->getStartLine() ?: null,
            );

            return;
        }

        $service = $this->addService($handlerClass->getName(), $this->graph->appModule, 'provider');
        if ($service !== null && (!$service->isWorker() || $service->lazy)) {
            $this->diagnostics->error(
                'query handler must be an eager worker-scoped provider: ' . $handlerClass->getName(),
                $handlerClass->getFileName() ?: null,
                $handlerClass->getStartLine() ?: null,
            );

            return;
        }
        $this->graph->queryHandlers[$query] = $handlerClass->getName();
    }

    /**
     * @param ReflectionClass<object> $owner
     * @return ReflectionClass<object>|null
     */
    private function eventReflection(string $event, ReflectionClass $owner): ?ReflectionClass
    {
        if (!$this->classExists($event)) {
            $this->diagnostics->error(
                'event class does not exist: ' . $event,
                $owner->getFileName() ?: null,
                $owner->getStartLine() ?: null,
            );

            return null;
        }

        $reflection = new ReflectionClass($event);
        if ($this->attribute($reflection, Event::class) === null) {
            $this->diagnostics->error(
                'listener event is missing #[Event]: ' . $event,
                $owner->getFileName() ?: null,
                $owner->getStartLine() ?: null,
            );

            return null;
        }

        return $reflection;
    }

    /**
     * @param ReflectionClass<object> $owner
     * @param class-string<object> $attribute
     */
    private function messageReflection(
        string $message,
        string $attribute,
        ReflectionClass $owner,
        string $kind,
    ): bool {
        if (!$this->classExists($message)) {
            $this->diagnostics->error(
                $kind . ' class does not exist: ' . $message,
                $owner->getFileName() ?: null,
                $owner->getStartLine() ?: null,
            );

            return false;
        }

        $reflection = new ReflectionClass($message);
        if ($this->attribute($reflection, $attribute) === null) {
            $this->diagnostics->error(
                $kind . ' is missing #[' . TypeName::short($attribute) . ']: ' . $message,
                $owner->getFileName() ?: null,
                $owner->getStartLine() ?: null,
            );

            return false;
        }

        return true;
    }

    /** @param ReflectionClass<object> $handler */
    private function validateHandlerSignature(ReflectionClass $handler, string $message): bool
    {
        if (!$handler->hasMethod('__invoke')) {
            $this->diagnostics->error(
                'handler must define __invoke(): ' . $handler->getName(),
                $handler->getFileName() ?: null,
                $handler->getStartLine() ?: null,
            );

            return false;
        }

        $method = $handler->getMethod('__invoke');
        $parameters = $method->getParameters();
        if (!$method->isPublic() || count($parameters) !== 1) {
            $this->diagnostics->error(
                'handler __invoke must be public and accept exactly one message: ' . $handler->getName(),
                $handler->getFileName() ?: null,
                $handler->getStartLine() ?: null,
            );

            return false;
        }

        $type = $parameters[0]->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin() || $type->getName() !== $message) {
            $this->diagnostics->error(
                'handler __invoke parameter must be exactly ' . $message . ': ' . $handler->getName(),
                $handler->getFileName() ?: null,
                $handler->getStartLine() ?: null,
            );

            return false;
        }

        return true;
    }

    private function connectBusServices(): void
    {
        if ($this->graph->eventListeners !== []) {
            $this->addService(\Stride\Events\EventBus::class, $this->graph->appModule, 'provider');
        }
        if ($this->graph->commandHandlers !== []) {
            $this->addService(\Stride\Events\CommandBus::class, $this->graph->appModule, 'provider');
        }
        if ($this->graph->queryHandlers !== []) {
            $this->addService(\Stride\Events\QueryBus::class, $this->graph->appModule, 'provider');
        }

        $eventBus = $this->graph->services[\Stride\Events\EventBus::class] ?? null;
        $commandBus = $this->graph->services[\Stride\Events\CommandBus::class] ?? null;
        $queryBus = $this->graph->services[\Stride\Events\QueryBus::class] ?? null;

        if ($eventBus !== null) {
            foreach ($this->graph->eventListeners as $listeners) {
                foreach ($listeners as $entry) {
                    $eventBus->dependencies[] = new Dependency(
                        parameter: 'listener_' . count($eventBus->dependencies),
                        type: $entry['listener'],
                        target: $entry['listener'],
                        kind: 'service',
                    );
                }
            }
        }
        if ($commandBus !== null) {
            foreach ($this->graph->commandHandlers as $handler) {
                $commandBus->dependencies[] = new Dependency(
                    parameter: 'handler_' . count($commandBus->dependencies),
                    type: $handler,
                    target: $handler,
                    kind: 'service',
                );
            }
        }
        if ($queryBus !== null) {
            foreach ($this->graph->queryHandlers as $handler) {
                $queryBus->dependencies[] = new Dependency(
                    parameter: 'handler_' . count($queryBus->dependencies),
                    type: $handler,
                    target: $handler,
                    kind: 'service',
                );
            }
        }
    }

    private function addService(string $class, string $module, string $kind): ?ServiceDefinition
    {
        if (!$this->classExists($class)) {
            $this->diagnostics->error($kind . ' class does not exist: ' . $class);

            return null;
        }

        $existing = $this->graph->services[$class] ?? null;
        if ($existing !== null) {
            if ($existing->kind === 'controller' && $existing->module !== $module) {
                $this->diagnostics->error(
                    'controller is registered in more than one module: ' . $class,
                    $this->graph->modules[$module]->file ?? null,
                    $this->graph->modules[$module]->line ?? null,
                    'a controller belongs to exactly one module',
                );
            }
            if ($existing->module !== $module && ($existing->kind === 'provider' || $kind === 'provider')) {
                $this->diagnostics->error(
                    'provider is registered in more than one module: ' . $class,
                    $this->graph->modules[$module]->file ?? null,
                    $this->graph->modules[$module]->line ?? null,
                    'one class is one instance per worker; list it once',
                );
            }
            if ($existing->kind === 'controller' && $kind === 'provider') {
                $this->diagnostics->error('controller must not be listed as a provider: ' . $class);
            }
            if ($existing->kind === 'controller' && $kind !== 'controller') {
                $this->diagnostics->error('controller must not be registered as a ' . $kind . ': ' . $class);
            }
            if ($existing->kind !== 'controller' && $kind === 'controller') {
                $this->diagnostics->error('class is already registered as a provider or middleware, not a controller: ' . $class);
            }

            return $existing;
        }

        if (isset($this->providerOwners[$class]) && $this->providerOwners[$class] !== $module) {
            $this->diagnostics->error('provider is registered in more than one module: ' . $class);

            return null;
        }

        $reflection = new ReflectionClass($class);
        if ($kind === 'middleware' && !is_a($class, MiddlewareInterface::class, true)) {
            $this->diagnostics->error('middleware must implement MiddlewareInterface: ' . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
        }
        if ($kind === 'exception_handler' && !is_a($class, ExceptionHandler::class, true)) {
            $this->diagnostics->error('exception handler must implement ExceptionHandler: ' . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
        }
        $lazy = false;
        $scope = 'worker';
        $providerAttribute = $this->attribute($reflection, Provider::class);
        if ($providerAttribute instanceof Provider) {
            $lazy = $providerAttribute->lazy;
            $scope = $providerAttribute->scope;
            if ($scope !== 'worker' && $scope !== 'request') {
                $this->diagnostics->error("invalid provider scope '{$scope}' on " . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null, "use 'worker' or 'request'");
                $scope = 'worker';
            }
        }
        if ($kind !== 'provider' && ($lazy || $scope !== 'worker')) {
            $this->diagnostics->error('only providers may be lazy or request-scoped: ' . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null);
            $lazy = false;
            $scope = 'worker';
        }
        if ($scope !== 'request' && is_a($class, RequestLifecycle::class, true)) {
            $this->diagnostics->error('RequestLifecycle may only be implemented by request-scoped providers: ' . $class, $reflection->getFileName() ?: null, $reflection->getStartLine() ?: null, "use #[Provider(scope: 'request')]");
        }

        $service = new ServiceDefinition(
            class: $class,
            module: $module,
            kind: $kind,
            lazy: $lazy,
            scope: $scope,
            file: $reflection->getFileName() ?: null,
            line: $reflection->getStartLine() ?: null,
        );
        $this->graph->services[$class] = $service;
        $this->providerOwners[$class] = $module;

        return $service;
    }

    private function discoverRoutes(): void
    {
        $controllers = array_filter($this->graph->services, static fn (ServiceDefinition $service): bool => $service->kind === 'controller');
        ksort($controllers);

        $verbs = [
            Get::class => 'GET',
            Post::class => 'POST',
            Put::class => 'PUT',
            Patch::class => 'PATCH',
            Delete::class => 'DELETE',
        ];

        foreach ($controllers as $service) {
            $reflection = new ReflectionClass($service->class);
            $controller = $this->attribute($reflection, Controller::class);
            if (!$controller instanceof Controller) {
                continue;
            }

            $classMiddleware = $this->middlewareClasses($reflection, $service->module);
            $classVersion = $this->attribute($reflection, Version::class);

            $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC);
            usort($methods, static fn (ReflectionMethod $a, ReflectionMethod $b): int => [$a->getStartLine(), $a->getName()] <=> [$b->getStartLine(), $b->getName()]);

            foreach ($methods as $method) {
                if ($method->isStatic() || $method->isConstructor()) {
                    continue;
                }

                $verb = null;
                $path = null;
                $declared = [];
                foreach ($verbs as $attributeClass => $verbName) {
                    $attribute = $this->attribute($method, $attributeClass);
                    if ($attribute instanceof RouteVerb) {
                        $declared[] = [$verbName, $attribute->path()];
                    }
                }
                if (count($declared) > 1) {
                    $names = implode(', ', array_map(static fn (array $pair): string => $pair[0] . ' ' . $pair[1], $declared));
                    $this->diagnostics->error(
                        'more than one route verb on ' . $method->getName() . '() (' . $names . ')',
                        $method->getFileName() ?: null,
                        $method->getStartLine() ?: null,
                        'one handler method is one route',
                    );

                    continue;
                }
                if ($declared !== []) {
                    [$verb, $path] = $declared[0];
                }

                if ($verb === null) {
                    $inferred = $this->inferConventionRoute($reflection, $method, $controller);
                    if ($inferred === null) {
                        continue;
                    }
                    [$verb, $path] = $inferred;
                }

                $pathError = null;
                $parsed = (new PathParser())->parse(
                    PathParser::join(
                        (string) ($this->config['prefix'] ?? ''),
                        $this->versionPrefix($this->attribute($method, Version::class) ?? $classVersion),
                        $controller->prefix,
                        (string) $path,
                    ),
                    $pathError,
                );
                if ($parsed === null) {
                    $this->diagnostics->error('invalid route path: ' . $pathError, $method->getFileName() ?: null, $method->getStartLine() ?: null);

                    continue;
                }

                $route = new RouteDefinition(
                    id: 0,
                    method: $verb,
                    path: $parsed->path,
                    shape: $parsed->shape,
                    controller: $service->class,
                    handler: $method->getName(),
                    returnType: $this->returnType($method),
                    file: $method->getFileName() ?: null,
                    line: $method->getStartLine() ?: null,
                );
                $route->params = $parsed->params;
                $methodMiddleware = $this->middlewareClasses($method, $service->module);
                $route->middleware = array_values(array_unique(array_merge($classMiddleware, $methodMiddleware)));

                foreach ($classMiddleware as $middleware) {
                    if (in_array($middleware, $methodMiddleware, true)) {
                        $this->diagnostics->error('middleware is declared both on the controller and method: ' . $middleware, $method->getFileName() ?: null, $method->getStartLine() ?: null);
                    }
                }

                $explicitName = $this->attribute($method, Name::class);
                $routeName = $explicitName instanceof Name
                    ? $explicitName->name
                    : $this->defaultRouteName($reflection->getName(), $controller, $method->getName());
                if (isset($this->routeNames[$routeName])) {
                    $this->diagnostics->error(
                        'duplicate route name: ' . $routeName,
                        $method->getFileName() ?: null,
                        $method->getStartLine() ?: null,
                        'names must be unique; #[Name] overrides the automatic prefix.handler name',
                    );
                } else {
                    $this->routeNames[$routeName] = ($method->getFileName() ?: '') . ':' . ($method->getStartLine() ?: 0);
                    $route->name = $routeName;
                }

                $declared = $route->returnType === null ? null : ltrim($route->returnType, '?');
                $returns = $this->attribute($method, Returns::class);
                $legacyResponse = $this->attribute($method, Response::class);
                $responseAttribute = null;
                if ($returns instanceof Returns && $legacyResponse instanceof Response) {
                    $this->diagnostics->error(
                        'route handler declares both #[Returns] and #[Response]',
                        $method->getFileName() ?: null,
                        $method->getStartLine() ?: null,
                        'use #[Returns] only; #[Response] is a deprecated alias',
                    );
                    $responseAttribute = $returns;
                } elseif ($returns instanceof Returns) {
                    $responseAttribute = $returns;
                } elseif ($legacyResponse instanceof Response) {
                    $responseAttribute = $legacyResponse;
                }

                if ($responseAttribute !== null) {
                    if ($responseAttribute->status < 100 || $responseAttribute->status > 599) {
                        $this->diagnostics->error('response status must be between 100 and 599', $method->getFileName() ?: null, $method->getStartLine() ?: null);
                    }
                    $shape = $responseAttribute->shape;
                    $inferred = false;
                    if ($shape === null
                        && !in_array($responseAttribute->status, [204, 205, 304], true)
                        && $declared !== null
                        && $this->isResponseDtoType($declared)) {
                        $shape = $declared;
                        $inferred = true;
                    }
                    $route->response = new ResponseContract($responseAttribute->status, $shape, $responseAttribute->contentType, $inferred);
                    if ($shape !== null) {
                        $this->registerDto($shape, $method->getFileName() ?: null, $method->getStartLine() ?: null);
                    }
                    $this->checkResponseContract($route, $method);
                } elseif ($declared !== null && $this->isResponseDtoType($declared)) {
                    // A handler returning a DTO has an implicit 200 JSON contract.
                    $route->response = new ResponseContract(200, $declared, null, true);
                    $this->registerDto($declared, $method->getFileName() ?: null, $method->getStartLine() ?: null);
                    $this->checkResponseContract($route, $method);
                }

                foreach ($method->getAttributes(Throws::class) as $attribute) {
                    try {
                        /** @var Throws $throw */
                        $throw = $attribute->newInstance();
                    } catch (Throwable $error) {
                        $this->diagnostics->error('invalid #[Throws]: ' . $error->getMessage(), $method->getFileName() ?: null, $method->getStartLine() ?: null);
                        continue;
                    }
                    if ($throw->status < 100 || $throw->status > 599) {
                        $this->diagnostics->error('#[Throws] status must be between 100 and 599', $method->getFileName() ?: null, $method->getStartLine() ?: null);
                    }
                    if (!$this->classExists($throw->exception)) {
                        $this->diagnostics->error('mapped exception class does not exist: ' . $throw->exception, $method->getFileName() ?: null, $method->getStartLine() ?: null);
                        continue;
                    }
                    $route->throws[] = new ThrowMapping(
                        exception: $throw->exception,
                        status: $throw->status,
                        code: $throw->code ?? TypeName::snake($throw->exception),
                        message: $throw->message,
                        file: $method->getFileName() ?: null,
                        line: $method->getStartLine() ?: null,
                    );
                }
                $this->checkThrowOrdering($route, $method);
                $this->suggestThrows($route, $method);

                $cache = $this->attribute($method, Cache::class);
                if ($cache instanceof Cache) {
                    if ($cache->maxAge < 0) {
                        $this->diagnostics->error('#[Cache] maxAge must not be negative', $method->getFileName() ?: null, $method->getStartLine() ?: null);
                    }
                    $route->cache = new CacheMetadata($cache->maxAge, $cache->public, $cache->etag);
                }
                $deprecated = $this->attribute($method, Deprecated::class);
                if ($deprecated instanceof Deprecated) {
                    $route->deprecated = new DeprecatedMetadata($deprecated->replacedBy);
                }

                $this->registerShape($route, $method);
                $this->graph->routes[] = $route;
            }
        }
    }

    /**
     * @param ReflectionClass<object>|ReflectionMethod $reflection
     * @return list<class-string>
     */
    private function middlewareClasses(ReflectionClass|ReflectionMethod $reflection, string $module): array
    {
        $classes = [];
        $attribute = $this->attribute($reflection, Middleware::class);
        if ($attribute instanceof Middleware) {
            foreach ($attribute->middleware as $middleware) {
                $this->addService($middleware, $module, 'middleware');
                if (!in_array($middleware, $classes, true)) {
                    $classes[] = $middleware;
                }
            }
        }

        return $classes;
    }

    /**
     * @param ReflectionClass<object> $controller
     * @return array{0: string, 1: string}|null
     */
    private function inferConventionRoute(ReflectionClass $controller, ReflectionMethod $method, Controller $attribute): ?array
    {
        $enabled = $attribute->inferRoutes || (bool) ($this->config['inference']['convention_routing'] ?? false);
        if (!$enabled) {
            return null;
        }

        $name = strtolower($method->getName());
        $first = $method->getParameters()[0] ?? null;
        $param = $first === null ? null : $first->getName();
        $parameter = $param === null ? '' : '/{' . $param . ':' . $this->routeTypeForParameter($first) . '}';

        return match (true) {
            in_array($name, ['index', 'list'], true) => ['GET', ''],
            in_array($name, ['create', 'store'], true) => ['POST', ''],
            in_array($name, ['show', 'find', 'get'], true) => ['GET', $parameter],
            in_array($name, ['update', 'replace'], true) => ['PUT', $parameter],
            in_array($name, ['patch', 'modify'], true) => ['PATCH', $parameter],
            in_array($name, ['delete', 'remove', 'destroy'], true) => ['DELETE', $parameter],
            default => null,
        };
    }

    private function routeTypeForParameter(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType && $type->getName() === 'int') {
            return 'int';
        }

        return 'string';
    }

    private function versionPrefix(?object $attribute): string
    {
        if (!$attribute instanceof Version) {
            return '';
        }

        return '/' . trim($attribute->version, '/');
    }

    private function defaultRouteName(string $controllerClass, Controller $controller, string $handler): string
    {
        $segments = [];
        foreach (explode('/', trim($controller->prefix, '/')) as $segment) {
            $segment = trim($segment);
            if ($segment === '' || str_contains($segment, '{') || str_contains($segment, '}')) {
                continue;
            }
            $segments[] = strtolower($segment);
        }
        if ($segments === []) {
            $short = TypeName::short($controllerClass);
            if (str_ends_with($short, 'Controller') && $short !== 'Controller') {
                $short = substr($short, 0, -strlen('Controller'));
            }
            $segments[] = strtolower($short);
        }

        return implode('.', $segments) . '.' . $handler;
    }

    private function isResponseDtoType(string $class): bool
    {
        return $this->isDtoClass(ltrim($class, '\\'));
    }

    private function returnType(ReflectionMethod $method): ?string
    {
        $type = $method->getReturnType();
        if ($type === null) {
            return null;
        }
        if (!$type instanceof ReflectionNamedType) {
            $this->diagnostics->error('union and intersection return types are not supported on route handlers', $method->getFileName() ?: null, $method->getStartLine() ?: null);

            return null;
        }

        return ($type->allowsNull() && $type->getName() !== 'null' ? '?' : '') . $type->getName();
    }

    private function registerShape(RouteDefinition $route, ReflectionMethod $method): void
    {
        $key = $route->method . ' ' . $route->shape;
        if (isset($this->routeShapes[$key])) {
            $other = $this->routeShapes[$key];
            $this->diagnostics->error(
                'route conflict: ' . $route->method . ' ' . $route->path . ' has the same shape as ' . $other->path,
                $method->getFileName() ?: null,
                $method->getStartLine() ?: null,
                'routes with the same method and path shape are ambiguous; use one type or a static segment',
            );

            return;
        }
        $this->routeShapes[$key] = $route;

        $optional = array_filter($route->params, static fn (RouteParam $param): bool => $param->optional);
        if ($optional !== []) {
            $parent = PathParser::parentShape($route->shape);
            $parentKey = $route->method . ' ' . $parent;
            if (isset($this->routeShapes[$parentKey])) {
                $other = $this->routeShapes[$parentKey];
                $this->diagnostics->error(
                    'route conflict: optional ' . $route->path . ' also matches ' . $other->path,
                    $method->getFileName() ?: null,
                    $method->getStartLine() ?: null,
                    'an optional final parameter claims its parent path; remove one of the routes',
                );
            } else {
                $this->routeShapes[$parentKey] = $route;
            }
        }
    }

    private function checkThrowOrdering(RouteDefinition $route, ReflectionMethod $method): void
    {
        $seen = [];
        foreach ($route->throws as $index => $mapping) {
            if (isset($seen[$mapping->exception])) {
                $this->diagnostics->error('duplicate #[Throws] mapping for ' . $mapping->exception, $method->getFileName() ?: null, $method->getStartLine() ?: null);
            }
            $seen[$mapping->exception] = true;

            foreach ($route->throws as $laterIndex => $later) {
                if ($laterIndex <= $index) {
                    continue;
                }
                if (is_subclass_of($later->exception, $mapping->exception)) {
                    $this->diagnostics->error(
                        '#[Throws] for ' . $later->exception . ' is unreachable after ' . $mapping->exception,
                        $method->getFileName() ?: null,
                        $method->getStartLine() ?: null,
                        'order more specific exceptions first',
                    );
                }
            }
        }
    }

    private function suggestThrows(RouteDefinition $route, ReflectionMethod $method): void
    {
        $file = $method->getFileName();
        $start = $method->getStartLine();
        $end = $method->getEndLine();
        if ($file === false || $start === false || $end === false) {
            return;
        }

        $mapped = ['HttpException' => true, 'ValidationException' => true];
        foreach ($route->throws as $mapping) {
            $mapped[TypeName::short($mapping->exception)] = true;
        }

        $suggested = [];
        foreach ($this->thrownInFile($file) as $thrown) {
            if ($thrown['line'] < $start || $thrown['line'] > $end) {
                continue;
            }
            $short = $thrown['class'];
            if (isset($mapped[$short]) || isset($suggested[$short])) {
                continue;
            }
            $suggested[$short] = true;
            $this->diagnostics->warning(
                'unmapped exception thrown: ' . $short,
                $file,
                $thrown['line'],
                'add #[Throws(' . $short . '::class, status)] to map it',
            );
        }
    }

    /** @return list<array{line: int, class: string}> */
    private function thrownInFile(string $file): array
    {
        if (isset($this->thrownExceptions[$file])) {
            return $this->thrownExceptions[$file];
        }

        $source = @file_get_contents($file);
        if ($source === false) {
            return $this->thrownExceptions[$file] = [];
        }

        $tokens = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $tokens[] = $token;
        }

        $thrown = [];
        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            $token = $tokens[$index];
            if (!is_array($token) || $token[0] !== T_THROW) {
                continue;
            }
            if (($tokens[$index + 1][0] ?? null) !== T_NEW) {
                continue;
            }
            $name = $tokens[$index + 2] ?? null;
            if (!is_array($name) || !in_array($name[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $thrown[] = ['line' => $token[2], 'class' => TypeName::short(ltrim($name[1], '\\'))];
        }

        return $this->thrownExceptions[$file] = $thrown;
    }

    private function checkResponseContract(RouteDefinition $route, ReflectionMethod $method): void
    {
        $contract = $route->response;
        if ($contract === null) {
            return;
        }

        $file = $method->getFileName() ?: null;
        $line = $method->getStartLine() ?: null;
        $declared = $route->returnType === null ? null : ltrim($route->returnType, '?');

        if (in_array($contract->status, [204, 205, 304], true)) {
            if ($contract->shape !== null) {
                $this->diagnostics->error(
                    'response status ' . $contract->status . ' cannot declare a response shape',
                    $file,
                    $line,
                    'a bodyless response has no JSON contract',
                );
            }
            if ($contract->contentType !== null) {
                $this->diagnostics->error(
                    'response status ' . $contract->status . ' cannot declare a content type',
                    $file,
                    $line,
                    'a bodyless response has no content',
                );
            }
            if ($declared !== null && !in_array($declared, ['null', 'void', 'never'], true) && !is_a($declared, \Stride\Http\Response::class, true)) {
                $this->diagnostics->error(
                    'response status ' . $contract->status . ' has no body but the handler declares ' . $route->returnType,
                    $file,
                    $line,
                    'return null or void for a bodyless response',
                );
            }

            return;
        }

        $shape = $contract->shape;
        if ($shape === null || $declared === null) {
            return;
        }
        if (in_array($declared, ['array', 'mixed', 'object', 'stdClass', 'JsonSerializable', 'iterable', 'Traversable'], true)) {
            return;
        }
        if (in_array($declared, ['null', 'void', 'never', 'int', 'float', 'string', 'bool'], true)) {
            $this->diagnostics->error(
                'response shape ' . $shape . ' is incompatible with declared return type ' . $route->returnType,
                $file,
                $line,
                'return an array or a DTO, or remove the response shape',
            );

            return;
        }
        if (class_exists($declared) || interface_exists($declared)) {
            if (interface_exists($declared) || (new ReflectionClass($declared))->isAbstract()) {
                return;
            }
            if (is_a($declared, 'Stride\\Http\\Response', true)
                || is_a('Stride\\Http\\Response', $declared, true)
                || is_a($declared, $shape, true)
                || is_a($shape, $declared, true)) {
                return;
            }
        }

        $this->diagnostics->error(
            'response shape ' . $shape . ' is not compatible with declared return type ' . $declared,
            $file,
            $line,
            'make the returned class extend the shape, or declare the response shape it actually produces',
        );
    }

    private function checkUrlCalls(): void
    {
        $routes = [];
        foreach ($this->graph->urls as $url) {
            $required = [];
            $known = [];
            foreach ($url->params as $name => $parameter) {
                $known[$name] = true;
                if (!($parameter['optional'] ?? false)) {
                    $required[$name] = true;
                }
            }
            $routes[$url->name] = [$required, $known];
        }

        $files = [];
        foreach ($this->graph->discovered as $class) {
            $files[$class->file] = true;
        }
        foreach (array_keys($files) as $file) {
            $this->scanUrlCalls($file, $routes);
        }
    }

    /** @param array<string, array{array<string, bool>, array<string, bool>}> $routes */
    private function scanUrlCalls(string $file, array $routes): void
    {
        $source = @file_get_contents($file);
        if ($source === false) {
            return;
        }

        $tokens = [];
        $line = 1;
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                $id = $token[0];
                $text = $token[1];
                $line = $token[2];
            } else {
                $id = null;
                $text = $token;
            }
            if ($id !== T_WHITESPACE && $id !== T_COMMENT && $id !== T_DOC_COMMENT) {
                $tokens[] = [$id, $text, $line];
            }
            $line += substr_count($text, "\n");
        }

        $count = count($tokens);
        for ($index = 0; $index < $count; $index++) {
            if ($tokens[$index][0] !== T_STRING || strtolower($tokens[$index][1]) !== 'to' || ($tokens[$index + 1][1] ?? null) !== '(') {
                continue;
            }
            $arrow = $tokens[$index - 1][1] ?? null;
            if ($arrow !== '->' && $arrow !== '::') {
                continue;
            }
            $receiver = strtolower($tokens[$index - 2][1] ?? '');
            if (!str_contains($receiver, 'urls') && $receiver !== '$url' && $receiver !== 'url') {
                continue;
            }

            $argument = $index + 2;
            if (($tokens[$argument][0] ?? null) !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $name = $this->stringLiteral($tokens[$argument][1]);
            if ($name === null) {
                continue;
            }
            $callLine = $tokens[$index][2];
            if (!isset($routes[$name])) {
                $this->diagnostics->error(
                    "unknown route name '" . $name . "' in Urls::to()",
                    $file,
                    $callLine,
                    'routes are auto-named from controller prefix + handler; override with #[Name]',
                );
                continue;
            }

            [$required, $known] = $routes[$name];
            $keys = [];
            $literalArray = false;
            $dynamic = false;
            $cursor = $argument + 1;
            $hasParameters = ($tokens[$cursor][1] ?? null) === ',';
            if ($hasParameters) {
                $cursor++;
                $open = null;
                if (($tokens[$cursor][0] ?? null) === T_ARRAY && ($tokens[$cursor + 1][1] ?? null) === '(') {
                    $open = '(';
                    $cursor++;
                } elseif (($tokens[$cursor][1] ?? null) === '[') {
                    $open = '[';
                }
                if ($open !== null) {
                    $literalArray = true;
                    $depth = 0;
                    for ($scan = $cursor; $scan < $count; $scan++) {
                        $text = $tokens[$scan][1];
                        if ($text === '[' || $text === '(') {
                            $depth++;
                            continue;
                        }
                        if ($text === ']' || $text === ')') {
                            $depth--;
                            if ($depth === 0) {
                                break;
                            }
                            continue;
                        }
                        if ($depth === 1 && $text === '...') {
                            // A spread can hide or add parameters: the call is dynamic.
                            $dynamic = true;
                            continue;
                        }
                        if ($depth === 1 && $tokens[$scan][0] === T_CONSTANT_ENCAPSED_STRING && ($tokens[$scan + 1][1] ?? null) === '=>') {
                            $key = $this->stringLiteral($text);
                            if ($key !== null) {
                                $keys[$key] = true;
                            }
                        }
                    }
                }
            }

            if ($literalArray && !$dynamic) {
                foreach (array_keys($required) as $parameter) {
                    if (!isset($keys[$parameter])) {
                        $this->diagnostics->error(
                            "Urls::to('" . $name . "') is missing required parameter '" . $parameter . "'",
                            $file,
                            $callLine,
                            'pass it in the parameter array',
                        );
                    }
                }
                foreach (array_keys($keys) as $parameter) {
                    if (!isset($known[$parameter])) {
                        $this->diagnostics->error(
                            "Urls::to('" . $name . "') has unknown parameter '" . $parameter . "'",
                            $file,
                            $callLine,
                            'only declared route parameters are accepted',
                        );
                    }
                }
            } elseif (!$hasParameters && $required !== []) {
                $this->diagnostics->error(
                    "Urls::to('" . $name . "') is missing required parameters",
                    $file,
                    $callLine,
                    'pass ' . implode(', ', array_keys($required)) . ' as an array',
                );
            }
        }
    }

    private function stringLiteral(string $literal): ?string
    {
        $quote = $literal[0] ?? null;
        if (($quote !== "'" && $quote !== '"') || strlen($literal) < 2) {
            return null;
        }
        $body = substr($literal, 1, -1);

        return $quote === '"' ? stripcslashes($body) : str_replace(['\\\\', "\\'"], ['\\', "'"], $body);
    }

    private function checkControllerRegistration(): void
    {
        foreach ($this->graph->discovered as $class) {
            if ($class->kind !== 'class' || !$this->classExists($class->class)) {
                continue;
            }
            $reflection = new ReflectionClass($class->class);
            if ($this->attribute($reflection, Controller::class) === null) {
                continue;
            }
            if (!isset($this->graph->services[$class->class])) {
                $this->diagnostics->error(
                    'controller is not registered in any module: ' . $class->class,
                    $class->file,
                    $class->line,
                    'add it to a #[Module(controllers: [...])] list',
                );
            }
        }
    }

    private function inferBindings(): void
    {
        foreach ($this->graph->modules as $module) {
            foreach ($module->bindings as $interface => $implementation) {
                if (isset($this->graph->bindings[$interface]) && $this->graph->bindings[$interface] !== $implementation) {
                    $this->diagnostics->error('interface is bound more than once: ' . $interface, $module->file, $module->line);
                    continue;
                }
                $this->graph->bindings[$interface] = $implementation;
                $this->autoRegisterProvider($implementation, $module->class, allowUndiscovered: true);
            }
        }

        foreach ($this->graph->bindings as $interface => $implementation) {
            if (!$this->classExists($implementation)) {
                continue;
            }
            if (!is_a($implementation, $interface, true)) {
                $this->diagnostics->error($implementation . ' does not implement ' . $interface);
            }
        }

        if (!($this->config['inference']['bindings'] ?? true)) {
            foreach ($this->graph->services as $service) {
                foreach ($this->constructorParameters($service) as $parameter) {
                    $class = $this->parameterClass($parameter);
                    if ($class === null) {
                        continue;
                    }
                    if (!interface_exists($class) && !(class_exists($class) && (new ReflectionClass($class))->isAbstract())) {
                        continue;
                    }
                    if (isset($this->graph->bindings[$class])) {
                        continue;
                    }
                    $this->diagnostics->error(
                        'interface dependency requires an explicit binding: ' . $class,
                        $service->file,
                        $service->line,
                        'add bindings: [' . $class . ' => Implementation::class]',
                    );
                }
            }

            return;
        }

        foreach ($this->graph->services as $service) {
            foreach ($this->constructorParameters($service) as $parameter) {
                $class = $this->parameterClass($parameter);
                if ($class === null || isset($this->graph->bindings[$class])) {
                    continue;
                }
                if (!interface_exists($class) && !((class_exists($class)) && (new ReflectionClass($class))->isAbstract())) {
                    continue;
                }
                $candidates = [];
                foreach ($this->graph->services as $candidate) {
                    if ($candidate->class === $class) {
                        continue;
                    }
                    if (is_a($candidate->class, $class, true)) {
                        $candidates[] = $candidate->class;
                    }
                }
                if (count($candidates) === 1) {
                    $this->graph->bindings[$class] = $candidates[0];
                } elseif (count($candidates) > 1) {
                    $this->diagnostics->error(
                        'ambiguous inferred binding for ' . $class . ' in ' . $service->class,
                        $service->file,
                        $service->line,
                        'candidates: ' . implode(', ', $candidates) . '; add an explicit bindings: entry',
                    );
                }
            }
        }
    }

    private function resolveAllServices(): void
    {
        $classes = array_keys($this->graph->services);
        sort($classes);
        foreach ($classes as $class) {
            $this->resolveService($class);
        }

        // auto-registration can append services while resolving; resolve until stable
        do {
            $before = count($this->resolvedServices);
            $remaining = array_values(array_diff(array_keys($this->graph->services), array_keys($this->resolvedServices)));
            sort($remaining);
            foreach ($remaining as $class) {
                $this->resolveService($class);
            }
        } while (count($this->resolvedServices) > $before);
    }

    private function resolveService(string $class): void
    {
        if (isset($this->resolvedServices[$class])) {
            return;
        }
        if (isset($this->loadingServices[$class])) {
            $position = array_search($class, $this->servicePath, true);
            $cycle = $position === false ? array_merge($this->servicePath, [$class]) : array_merge(array_slice($this->servicePath, $position), [$class]);
            $this->diagnostics->error('dependency cycle: ' . implode(' -> ', $cycle), $this->graph->services[$class]->file ?? null, $this->graph->services[$class]->line ?? null);

            return;
        }

        $service = $this->graph->services[$class] ?? null;
        if ($service === null) {
            return;
        }

        $this->loadingServices[$class] = true;
        $this->servicePath[] = $class;

        foreach ($this->constructorParameters($service) as $parameter) {
            $this->resolveDependency($service, $parameter);
        }

        array_pop($this->servicePath);
        unset($this->loadingServices[$class]);
        $this->resolvedServices[$class] = true;
    }

    private function resolveDependency(ServiceDefinition $service, ReflectionParameter $parameter): void
    {
        $optional = $this->attribute($parameter, Optional::class) !== null;
        $proxy = false;
        $type = $parameter->getType();
        if ($type === null) {
            if (!$parameter->isDefaultValueAvailable()) {
                if ($optional) {
                    $this->addNullDependency($service, $parameter, 'mixed');
                } else {
                    $this->diagnostics->error('constructor parameter $' . $parameter->getName() . ' has no type and no default in ' . $service->class, $service->file, $service->line);
                }
            }

            return;
        }
        if (!$type instanceof ReflectionNamedType) {
            if ($optional && $parameter->isDefaultValueAvailable()) {
                return;
            }
            if ($optional && $type->allowsNull()) {
                $this->addNullDependency($service, $parameter, 'mixed');

                return;
            }
            if ($optional) {
                $this->diagnostics->error('#[Optional] $' . $parameter->getName() . ' in ' . $service->class . ' must be nullable or have a default', $service->file, $service->line);
            } else {
                $this->diagnostics->error('union and intersection constructor dependencies are not supported: $' . $parameter->getName() . ' in ' . $service->class, $service->file, $service->line);
            }

            return;
        }

        $name = $type->getName();
        if ($type->isBuiltin()) {
            if ($parameter->isDefaultValueAvailable()) {
                return;
            }
            if ($type->allowsNull()) {
                $this->addNullDependency($service, $parameter, $name);

                return;
            }
            if ($optional) {
                $this->diagnostics->error('#[Optional] $' . $parameter->getName() . ' in ' . $service->class . ' must be nullable or have a default', $service->file, $service->line);
            } else {
                $this->diagnostics->error('scalar dependency $' . $parameter->getName() . ' needs a default in ' . $service->class, $service->file, $service->line);
            }

            return;
        }

        $class = $name;
        $kind = 'service';
        $target = $class;

        if (in_array($class, [
            \Stride\Events\EventBus::class,
            \Stride\Events\CommandBus::class,
            \Stride\Events\QueryBus::class,
        ], true)) {
            $this->addService($class, $this->graph->appModule, 'provider');
        }

        if ($class === \Stride\Config\Config::class) {
            $kind = 'config';
            $target = $class;
        } elseif ($class === \Stride\Http\Urls::class) {
            $kind = 'urls';
            $target = $class;
        } elseif ($class === \Stride\Http\Request::class) {
            if ($service->scope !== 'request') {
                $this->diagnostics->error('Request can only be injected into request-scoped providers: ' . $service->class, $service->file, $service->line, 'take Request as a route handler parameter instead');
            }
            $kind = 'request';
            $target = $class;
        } else {
            if (isset($this->graph->bindings[$class])) {
                $target = $this->graph->bindings[$class];
            } elseif (interface_exists($class) || (class_exists($class) && (new ReflectionClass($class))->isAbstract())) {
                if (!($this->config['inference']['bindings'] ?? true)) {
                    if ($parameter->isDefaultValueAvailable()) {
                        return;
                    }
                    if ($type->allowsNull()) {
                        $this->addNullDependency($service, $parameter, $class);

                        return;
                    }
                    $this->diagnostics->error('cannot resolve ' . $class . ' for ' . $service->class, $service->file, $service->line);

                    return;
                }
            }

            if (!isset($this->graph->services[$target])) {
                if ($parameter->isDefaultValueAvailable()) {
                    return;
                }
                if ($type->allowsNull()) {
                    $this->addNullDependency($service, $parameter, $class);

                    return;
                }
                if ($optional) {
                    $this->diagnostics->error('#[Optional] $' . $parameter->getName() . ' in ' . $service->class . ' must be nullable or have a default', $service->file, $service->line);

                    return;
                }
                // fallback in case a provider was not reachable in the
                // materialization pass above
                $this->autoRegisterProvider($target, $service->module);
            }

            if (!isset($this->graph->services[$target])) {
                $this->diagnostics->error(
                    'cannot resolve ' . $class . ' for ' . $service->class,
                    $service->file,
                    $service->line,
                    'add ' . TypeName::short($class) . ' to a module\'s providers, bind an interface in bindings, or make the dependency optional',
                );

                return;
            }

            $dependency = $this->graph->services[$target];
            if ($dependency->scope === 'request' && $service->scope === 'worker') {
                // route middleware is built per request in the generated
                // pipeline, so it may consume request-scoped providers;
                // global middleware is built once at boot and may not
                $routeMiddlewareOnly = is_a($service->class, MiddlewareInterface::class, true)
                    && !in_array($service->class, $this->graph->globalMiddleware, true);
                if ($routeMiddlewareOnly) {
                    $routeMiddlewareOnly = false;
                    foreach ($this->graph->routes as $route) {
                        if (in_array($service->class, $route->middleware, true)) {
                            $routeMiddlewareOnly = true;
                            break;
                        }
                    }
                }
                if (!$routeMiddlewareOnly) {
                    $this->diagnostics->error(
                        'worker-scoped ' . $service->class . ' cannot inject request-scoped ' . $target,
                        $service->file,
                        $service->line,
                        'inject request-scoped providers as handler parameters or into route middleware instead',
                    );
                }
            }
            if ($dependency->lazy && $service->scope === 'worker' && !$service->lazy && $service->kind !== 'controller') {
                // controllers construct lazily with their lazy dependencies;
                // other eager consumers need an interface proxy to defer
                if ($this->lazyProxyEligible($class, $service)) {
                    $proxy = true;
                } else {
                    $this->diagnostics->error(
                        'lazy provider ' . $target . ' cannot be injected into eager provider ' . $service->class,
                        $service->file,
                        $service->line,
                        'inject an interface and enable providers.lazy_proxy, or mark the consumer lazy too',
                    );
                }
            }
            if (!$this->canSee($service->module, $target)) {
                $dependencyModule = $dependency->module;
                $this->diagnostics->error(
                    $service->class . ' cannot inject ' . $target . ' from module ' . $dependencyModule,
                    $service->file,
                    $service->line,
                    'export the provider and import the module',
                );
            }

            $this->resolveService($target);
        }

        $service->dependencies[] = new Dependency(
            parameter: $parameter->getName(),
            type: $class,
            target: $target,
            kind: $kind,
            file: $service->file,
            line: $service->line,
            proxy: $proxy,
        );
    }

    /**
     * Materialize the provider closure reachable from controllers, middleware,
     * binding implementations, exports and exception handlers. Only classes
     * actually needed by a resolved service are registered; unused discovered
     * classes are never scanned into services.
     */
    private function materializeProviders(): void
    {
        $queue = array_keys($this->graph->services);
        sort($queue);
        $seen = [];
        while ($queue !== []) {
            $class = (string) array_shift($queue);
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;
            $service = $this->graph->services[$class] ?? null;
            if ($service === null || !$this->classExists($class)) {
                continue;
            }
            foreach ($this->constructorParameters($service) as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                    continue;
                }
                $name = $type->getName();
                if (in_array($name, [\Stride\Config\Config::class, \Stride\Http\Urls::class, \Stride\Http\Request::class], true)) {
                    continue;
                }
                $target = $this->graph->bindings[$name] ?? $name;
                if (!isset($this->graph->services[$target])) {
                    if ($parameter->isDefaultValueAvailable()
                        || $type->allowsNull()
                        || $this->attribute($parameter, Optional::class) !== null) {
                        continue;
                    }
                    $this->autoRegisterProvider($target, $service->module);
                }
                if (isset($this->graph->services[$target])) {
                    $queue[] = $target;
                }
            }
        }
    }

    private function isRequestScopedProviderClass(string $class): bool
    {
        if (isset($this->graph->dtos[$class]) || !class_exists($class)) {
            return false;
        }
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            return false;
        }
        $attribute = $this->attribute($reflection, Provider::class);

        return $attribute instanceof Provider && $attribute->scope === 'request';
    }

    private function canAutoRegisterProvider(string $class, bool $allowUndiscovered): bool
    {
        if (isset($this->graph->services[$class]) || isset($this->graph->dtos[$class])) {
            return false;
        }
        if (!class_exists($class)) {
            return false;
        }
        $reflection = new ReflectionClass($class);
        if (!$reflection->isInstantiable()) {
            return false;
        }
        if (!$allowUndiscovered && !isset($this->graph->discovered[$class])) {
            return false;
        }

        return true;
    }

    private function autoRegisterProvider(string $class, string $module, bool $allowUndiscovered = false): ?ServiceDefinition
    {
        if (isset($this->graph->services[$class])) {
            return $this->graph->services[$class];
        }
        if (!$this->canAutoRegisterProvider($class, $allowUndiscovered)) {
            return null;
        }

        return $this->addService($class, $module, 'provider');
    }

    /**
     * providers.auto_lazy: worker providers reachable from route handlers but
     * never from core roots (global middleware, exception handler) become lazy,
     * as long as every consumer is a controller, a lazy provider, a
     * request-scoped provider, or another such handler-only provider. Eager
     * non-controller consumers keep their dependencies eager.
     */
    private function applyAutoLazy(): void
    {
        if (!($this->config['providers']['auto_lazy'] ?? false)) {
            return;
        }

        /** @var array<string, list<string>> $edges */
        $edges = [];
        foreach ($this->graph->services as $class => $service) {
            $targets = [];
            if (class_exists($class)) {
                $constructor = (new ReflectionClass($class))->getConstructor();
                foreach ($constructor?->getParameters() ?? [] as $parameter) {
                    foreach ($this->namedParameterTypes($parameter) as $name) {
                        $target = $this->graph->bindings[$name] ?? $name;
                        if (isset($this->graph->services[$target])) {
                            $targets[] = $target;
                        }
                    }
                }
            }
            $edges[$class] = array_values(array_unique($targets));
        }

        foreach ($this->graph->routes as $route) {
            if (!isset($this->graph->services[$route->controller]) || !method_exists($route->controller, $route->handler)) {
                continue;
            }
            $method = new ReflectionMethod($route->controller, $route->handler);
            foreach ($method->getParameters() as $parameter) {
                foreach ($this->namedParameterTypes($parameter) as $name) {
                    $target = $this->graph->bindings[$name] ?? $name;
                    if (isset($this->graph->services[$target])) {
                        $edges[$route->controller][] = $target;
                    }
                }
            }
        }
        foreach ($edges as $class => $targets) {
            $edges[$class] = array_values(array_unique($targets));
        }

        $reachable = static function (array $roots) use ($edges): array {
            $seen = [];
            $queue = array_values($roots);
            while ($queue !== []) {
                $current = (string) array_shift($queue);
                if (isset($seen[$current])) {
                    continue;
                }
                $seen[$current] = true;
                foreach ($edges[$current] ?? [] as $next) {
                    $queue[] = $next;
                }
            }

            return $seen;
        };

        $coreRoots = $this->graph->globalMiddleware;
        if ($this->graph->exceptionHandler !== null) {
            $coreRoots[] = $this->graph->exceptionHandler;
        }
        foreach ([
            \Stride\Events\EventBus::class,
            \Stride\Events\CommandBus::class,
            \Stride\Events\QueryBus::class,
        ] as $busClass) {
            if (isset($this->graph->services[$busClass])) {
                $coreRoots[] = $busClass;
            }
        }
        foreach ($this->graph->eventListeners as $entries) {
            foreach ($entries as $entry) {
                $coreRoots[] = $entry['listener'];
            }
        }
        foreach ($this->graph->commandHandlers as $handler) {
            $coreRoots[] = $handler;
        }
        foreach ($this->graph->queryHandlers as $handler) {
            $coreRoots[] = $handler;
        }
        $coreReachable = $reachable($coreRoots);

        $controllerRoots = [];
        foreach ($this->graph->services as $class => $service) {
            if ($service->kind === 'controller') {
                $controllerRoots[] = $class;
            }
        }
        $handlerReachable = $reachable($controllerRoots);

        /** @var array<string, list<string>> $consumers */
        $consumers = [];
        foreach ($edges as $consumer => $targets) {
            foreach ($targets as $target) {
                $consumers[$target][] = $consumer;
            }
        }

        foreach ($this->graph->services as $class => $service) {
            if ($service->kind !== 'provider' || !$service->isWorker() || $service->lazy || !isset($handlerReachable[$class]) || isset($coreReachable[$class])) {
                continue;
            }
            $candidate = true;
            foreach ($consumers[$class] ?? [] as $consumerClass) {
                $consumer = $this->graph->services[$consumerClass];
                $handlerOnly = isset($handlerReachable[$consumerClass]) && !isset($coreReachable[$consumerClass]);
                if ($consumer->kind !== 'controller' && !$consumer->lazy && $consumer->scope !== 'request' && !$handlerOnly) {
                    $candidate = false;
                    break;
                }
            }
            if ($candidate) {
                $service->lazy = true;
                $service->autoLazy = true;
            }
        }
    }

    /** @return list<string> */
    private function namedParameterTypes(ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType) {
            return $type->isBuiltin() ? [] : [$type->getName()];
        }
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            $names = [];
            foreach ($type->getTypes() as $inner) {
                if ($inner instanceof ReflectionNamedType && !$inner->isBuiltin()) {
                    $names[] = $inner->getName();
                }
            }

            return $names;
        }

        return [];
    }

    /**
     * Whether an eager consumer may receive a generated proxy for a lazy
     * provider bound to the interface it declared. Static methods and
     * `static` return types cannot be forwarded through an instance proxy.
     */
    private function lazyProxyEligible(string $interface, ServiceDefinition $service): bool
    {
        if (!($this->config['providers']['lazy_proxy'] ?? false) || !interface_exists($interface)) {
            return false;
        }

        $reflection = new ReflectionClass($interface);
        foreach ($reflection->getMethods() as $method) {
            if ($method->isStatic()) {
                $this->diagnostics->error(
                    'lazy proxy cannot forward static method ' . $interface . '::' . $method->getName() . ' required by ' . $service->class,
                    $service->file,
                    $service->line,
                    'remove the static method or mark the consumer lazy',
                );

                return false;
            }
            $return = $method->getReturnType();
            if ($return instanceof ReflectionNamedType && $return->getName() === 'static') {
                $this->diagnostics->error(
                    'lazy proxy cannot forward ' . $interface . '::' . $method->getName() . ' with a static return type required by ' . $service->class,
                    $service->file,
                    $service->line,
                    'change the return type or mark the consumer lazy',
                );

                return false;
            }
            foreach ($method->getParameters() as $parameter) {
                $default = $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null;
                if (is_object($default) && !$default instanceof \BackedEnum && !$default instanceof \UnitEnum) {
                    $this->diagnostics->error(
                        'lazy proxy cannot reproduce the object default of ' . $interface . '::' . $method->getName() . ' required by ' . $service->class,
                        $service->file,
                        $service->line,
                        'remove the object default or mark the consumer lazy',
                    );

                    return false;
                }
            }
        }

        return true;
    }

    private function addNullDependency(ServiceDefinition $service, ReflectionParameter $parameter, string $type): void
    {
        $service->dependencies[] = new Dependency(
            parameter: $parameter->getName(),
            type: $type,
            target: '',
            kind: 'null',
            file: $service->file,
            line: $service->line,
        );
    }

    private function canSee(string $consumerModule, string $target): bool
    {
        $targetService = $this->graph->services[$target] ?? null;
        if ($targetService === null) {
            return false;
        }
        $targetModule = $targetService->module;
        if ($consumerModule === $targetModule) {
            return true;
        }
        $module = $this->graph->modules[$consumerModule] ?? null;
        if ($module === null || !in_array($targetModule, $module->imports, true)) {
            return false;
        }
        $targetModuleDefinition = $this->graph->modules[$targetModule] ?? null;

        return $targetModuleDefinition !== null && in_array($target, $targetModuleDefinition->exports, true);
    }

    private function bindHandlers(): void
    {
        foreach ($this->graph->routes as $route) {
            $reflection = new ReflectionMethod($route->controller, $route->handler);
            $controllerService = $this->graph->services[$route->controller] ?? null;
            $controllerModule = $controllerService !== null ? $controllerService->module : $this->graph->appModule;
            $routeParams = [];
            foreach ($route->params as $param) {
                $routeParams[$param->name] = $param;
            }

            $boundRouteParams = [];
            $bodyCount = 0;
            $bindings = [];

            foreach ($reflection->getParameters() as $parameter) {
                $type = $parameter->getType();
                if (!$type instanceof ReflectionNamedType) {
                    $this->diagnostics->error('route handler parameter $' . $parameter->getName() . ' must have a single named type', $route->file, $route->line);
                    continue;
                }
                $typeName = $type->getName();
                $nullable = $type->allowsNull();
                $hasDefault = $parameter->isDefaultValueAvailable();
                $default = $hasDefault ? $parameter->getDefaultValue() : null;

                $body = $this->attribute($parameter, Body::class);
                $query = $this->attribute($parameter, Query::class);
                $header = $this->attribute($parameter, Header::class);

                if ((($body !== null) + ($query !== null) + ($header !== null)) > 1) {
                    $this->diagnostics->error('route handler parameter $' . $parameter->getName() . ' cannot combine #[Body], #[Query] and #[Header]', $route->file, $route->line);
                    continue;
                }

                if ($body instanceof Body) {
                    $bodyCount++;
                    if (!$this->isDtoClass($typeName)) {
                        $this->diagnostics->error('#[Body] parameter $' . $parameter->getName() . ' must be a DTO class', $route->file, $route->line);
                        continue;
                    }
                    $this->registerDto($typeName, $route->file, $route->line);
                    $bindings[] = new HandlerBinding('body', $parameter->getName(), $typeName, nullable: $nullable, hasDefault: $hasDefault, default: $default, name: $body->name, dto: TypeName::stripNullable($typeName));
                    continue;
                }

                if ($query instanceof Query) {
                    $name = $query->name ?? $parameter->getName();
                    if ($type->isBuiltin() && !TypeName::isScalar($typeName)) {
                        $this->diagnostics->error('#[Query] parameter $' . $parameter->getName() . ' must be scalar or a backed enum', $route->file, $route->line);
                        continue;
                    }
                    if (!$type->isBuiltin() && !$this->isBackedEnum($typeName)) {
                        $this->diagnostics->error('#[Query] parameter $' . $parameter->getName() . ' must be scalar or a backed enum', $route->file, $route->line);
                        continue;
                    }
                    $bindings[] = new HandlerBinding('query', $parameter->getName(), TypeName::stripNullable($typeName), $nullable, $hasDefault, $default, $name, enum: $this->isBackedEnum($typeName) ? $typeName : null);
                    continue;
                }

                if ($header instanceof Header) {
                    if ($typeName !== 'string' && $typeName !== 'mixed') {
                        $this->diagnostics->error('#[Header] parameter $' . $parameter->getName() . ' must be string', $route->file, $route->line);
                        continue;
                    }
                    $bindings[] = new HandlerBinding('header', $parameter->getName(), 'string', $nullable, $hasDefault, $default, $header->name);
                    continue;
                }

                if ($typeName === \Stride\Http\Request::class) {
                    $bindings[] = new HandlerBinding('request', $parameter->getName(), $typeName);
                    continue;
                }
                if ($typeName === \Stride\Http\Response::class) {
                    $this->diagnostics->error('route handlers return Response; they cannot inject it as parameter $' . $parameter->getName(), $route->file, $route->line);
                    continue;
                }

                $service = $this->graph->services[$typeName] ?? null;
                if ($service === null && !$type->isBuiltin() && $this->isRequestScopedProviderClass($typeName)) {
                    $service = $this->autoRegisterProvider($typeName, $controllerModule);
                }
                if ($service !== null) {
                    if ($service->scope !== 'request') {
                        $this->diagnostics->error('route handlers may only inject request-scoped providers directly: ' . $typeName, $route->file, $route->line, 'inject worker providers into the controller constructor');
                        continue;
                    }
                    if (!$this->canSee($controllerModule, $typeName)) {
                        $this->diagnostics->error(
                            $route->controller . ' cannot inject ' . $typeName . ' from module ' . $service->module,
                            $route->file,
                            $route->line,
                            'export the provider and import the module',
                        );
                        continue;
                    }
                    $bindings[] = new HandlerBinding('provider', $parameter->getName(), $typeName, provider: $typeName);
                    continue;
                }

                if (isset($routeParams[$parameter->getName()])) {
                    $routeParam = $routeParams[$parameter->getName()];
                    $compatible = $this->routeParameterMatches($routeParam, $typeName, $type);
                    if (!$compatible) {
                        $this->diagnostics->error('route parameter {' . $routeParam->name . ':' . $routeParam->type . '} is incompatible with $' . $parameter->getName() . ':' . $typeName, $route->file, $route->line);
                        continue;
                    }
                    if ($routeParam->optional && !$routeParam->hasDefault && !$hasDefault && !$nullable) {
                        $boundRouteParams[$parameter->getName()] = true;
                        $this->diagnostics->error('optional route parameter {' . $routeParam->name . '} needs a nullable or defaulted handler parameter $' . $parameter->getName(), $route->file, $route->line);
                        continue;
                    }
                    $routeDefault = $routeParam->hasDefault ? $routeParam->default : ($hasDefault ? $default : null);
                    $bindings[] = new HandlerBinding('route', $parameter->getName(), TypeName::stripNullable($typeName), $nullable, $routeParam->hasDefault || $hasDefault || $nullable, $routeDefault, $routeParam->name, enum: $this->isBackedEnum($typeName) ? $typeName : null);
                    $boundRouteParams[$parameter->getName()] = true;
                    continue;
                }

                if ($type->isBuiltin() && TypeName::isScalar($typeName)) {
                    if (!($this->config['inference']['parameters'] ?? true)) {
                        $this->diagnostics->error('cannot infer binding for $' . $parameter->getName() . '; add #[Query]', $route->file, $route->line);
                        continue;
                    }
                    $bindings[] = new HandlerBinding('query', $parameter->getName(), $typeName, $nullable, $hasDefault, $default, $parameter->getName());
                    continue;
                }

                if ($this->isBackedEnum($typeName) && !$type->isBuiltin()) {
                    if (!($this->config['inference']['parameters'] ?? true)) {
                        $this->diagnostics->error('cannot infer binding for $' . $parameter->getName() . '; add #[Query]', $route->file, $route->line);
                        continue;
                    }
                    $bindings[] = new HandlerBinding('query', $parameter->getName(), $typeName, $nullable, $hasDefault, $default, $parameter->getName(), enum: $typeName);
                    continue;
                }

                if ($this->isDtoClass($typeName)) {
                    if (!($this->config['inference']['parameters'] ?? true)) {
                        $this->diagnostics->error('cannot infer binding for $' . $parameter->getName() . '; add #[Body]', $route->file, $route->line);
                        continue;
                    }
                    $this->registerDto($typeName, $route->file, $route->line);
                    $isBody = in_array($route->method, ['POST', 'PUT', 'PATCH'], true);
                    if ($isBody) {
                        $bodyCount++;
                        $bindings[] = new HandlerBinding('body', $parameter->getName(), $typeName, nullable: $nullable, hasDefault: $hasDefault, default: $default, dto: $typeName);
                    } else {
                        $bindings[] = new HandlerBinding('query_dto', $parameter->getName(), $typeName, dto: $typeName);
                    }
                    continue;
                }

                if ($hasDefault || $nullable) {
                    $bindings[] = new HandlerBinding('default', $parameter->getName(), TypeName::stripNullable($typeName), $nullable, $hasDefault, $default);
                    continue;
                }

                $this->diagnostics->error('cannot resolve route handler parameter $' . $parameter->getName() . ':' . $typeName, $route->file, $route->line, 'add an explicit #[Body], #[Query] or #[Header] attribute');
            }

            if ($bodyCount > 1) {
                $this->diagnostics->error('route has more than one body parameter', $route->file, $route->line);
            }
            foreach ($routeParams as $name => $param) {
                if (!isset($boundRouteParams[$name])) {
                    $this->diagnostics->error('route parameter {' . $name . '} is not bound to a handler parameter', $route->file, $route->line, 'add a $' . $name . ' parameter to ' . $route->handler . '()');
                }
            }

            $route->bindings = $bindings;
        }
    }

    private function routeParameterMatches(RouteParam $routeParam, string $typeName, ReflectionNamedType $type): bool
    {
        if ($this->isBackedEnum($typeName)) {
            return true;
        }
        if ($routeParam->type === 'int') {
            return $typeName === 'int';
        }

        return $typeName === 'string' || $typeName === 'mixed';
    }

    private function registerDto(string $class, ?string $file, ?int $line): void
    {
        if (isset($this->graph->dtos[$class])) {
            return;
        }
        if (isset($this->graph->services[$class])) {
            $this->diagnostics->error('class is both a provider and a DTO shape: ' . $class, $file, $line, 'DTOs are plain data classes and must not be listed in providers');
            return;
        }
        if (!$this->classExists($class) || !(new ReflectionClass($class))->isInstantiable()) {
            $this->diagnostics->error('DTO class is not instantiable: ' . $class, $file, $line);

            return;
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            $this->diagnostics->error('DTO must declare a constructor with promoted properties: ' . $class, $file, $line);

            return;
        }

        $properties = [];
        foreach ($constructor->getParameters() as $parameter) {
            if (!$parameter->isPromoted()) {
                $this->diagnostics->error('DTO constructor parameter $' . $parameter->getName() . ' must be promoted', $file, $line);
                continue;
            }
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType) {
                $this->diagnostics->error('DTO property $' . $parameter->getName() . ' must have a single named type', $file, $line);
                continue;
            }
            $typeName = $type->getName();
            $enum = null;
            if (!$type->isBuiltin()) {
                if (!$this->isBackedEnum($typeName)) {
                    $this->diagnostics->error('unsupported DTO property type ' . $typeName . ' on $' . $parameter->getName(), $file, $line);
                    continue;
                }
                $enum = $typeName;
            } elseif (!in_array($typeName, ['string', 'int', 'float', 'bool', 'array'], true)) {
                $this->diagnostics->error('unsupported DTO property type ' . $typeName . ' on $' . $parameter->getName(), $file, $line);
                continue;
            }

            $rules = [];
            $nullable = $type->allowsNull();
            if ($parameter->isDefaultValueAvailable()) {
                $defaultValue = $parameter->getDefaultValue();
                if ($defaultValue !== null && !$this->defaultMatchesType($defaultValue, $typeName, $enum)) {
                    $this->diagnostics->error('default value for $' . $parameter->getName() . ' does not match type ' . $typeName, $file, $line);
                    continue;
                }
            }
            foreach ($parameter->getAttributes() as $attribute) {
                try {
                    $instance = $attribute->newInstance();
                } catch (Throwable $error) {
                    $this->diagnostics->error('invalid validation attribute on $' . $parameter->getName() . ': ' . $error->getMessage(), $file, $line);
                    continue;
                }
                if ($instance instanceof Min || $instance instanceof Max) {
                    if (!in_array($typeName, ['int', 'float'], true)) {
                        $this->diagnostics->error(TypeName::short($instance::class) . ' requires an int or float property: $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    $rules[] = ['rule' => $instance instanceof Min ? 'min' : 'max', 'arg' => $instance->value];
                } elseif ($instance instanceof MinLength || $instance instanceof MaxLength) {
                    if ($typeName !== 'string') {
                        $this->diagnostics->error(TypeName::short($instance::class) . ' requires a string property: $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    $rules[] = ['rule' => $instance instanceof MinLength ? 'minLength' : 'maxLength', 'arg' => $instance->value];
                } elseif ($instance instanceof Email) {
                    if ($typeName !== 'string') {
                        $this->diagnostics->error('Email requires a string property: $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    $rules[] = ['rule' => 'email', 'arg' => null];
                } elseif ($instance instanceof Regex) {
                    if ($typeName !== 'string') {
                        $this->diagnostics->error('Regex requires a string property: $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    if (@preg_match($instance->pattern, '') === false) {
                        $this->diagnostics->error('invalid regex pattern on $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    $rules[] = ['rule' => 'regex', 'arg' => $instance->pattern];
                } elseif ($instance instanceof In) {
                    if ($typeName === 'array') {
                        $this->diagnostics->error('In requires a scalar or enum property: $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    $backing = $enum === null ? $typeName : $this->enumBackingType($enum);
                    foreach ($instance->values as $value) {
                        $compatible = match ($backing) {
                            'int' => is_int($value),
                            'float' => is_int($value) || is_float($value),
                            'string' => is_string($value),
                            'bool' => is_bool($value),
                            default => false,
                        };
                        if (!$compatible) {
                            $this->diagnostics->error('In values must match the ' . $typeName . ' property type: $' . $parameter->getName(), $file, $line);
                            continue 2;
                        }
                    }
                    $rules[] = ['rule' => 'in', 'arg' => $instance->values];
                } elseif ($instance instanceof Nullable) {
                    if (!$nullable) {
                        $this->diagnostics->error('#[Nullable] requires a nullable property type (?type): $' . $parameter->getName(), $file, $line);
                        continue;
                    }
                    $nullable = true;
                }
            }

            $properties[] = new DtoProperty(
                name: $parameter->getName(),
                type: $typeName,
                nullable: $nullable,
                hasDefault: $parameter->isDefaultValueAvailable(),
                default: $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
                enumClass: $enum,
                rules: $rules,
            );
        }

        $this->graph->dtos[$class] = new DtoDefinition(
            class: $class,
            properties: $properties,
            file: $reflection->getFileName() ?: $file,
            line: $reflection->getStartLine() ?: $line,
        );
    }

    private function validateParallelTasks(): void
    {
        foreach ($this->graph->discovered as $discovered) {
            if (!$this->classExists($discovered->class)) {
                continue;
            }
            $reflection = new ReflectionClass($discovered->class);
            if ($reflection->getAttributes(\Stride\Attributes\ParallelTask::class) === []) {
                continue;
            }

            if ($reflection->isAbstract() || $reflection->isInterface() || $reflection->isTrait() || $reflection->isEnum()) {
                $this->diagnostics->error(
                    '#[ParallelTask] class must be concrete: ' . $discovered->class,
                    $discovered->file,
                    $discovered->line,
                );
                continue;
            }

            if (!$reflection->hasMethod('__invoke')) {
                $this->diagnostics->error(
                    '#[ParallelTask] class must define a public __invoke() method: ' . $discovered->class,
                    $discovered->file,
                    $discovered->line,
                );
                continue;
            }

            $invoke = $reflection->getMethod('__invoke');
            if (!$invoke->isPublic() || $invoke->isStatic() || $invoke->getNumberOfParameters() > 1) {
                $this->diagnostics->error(
                    '#[ParallelTask]::__invoke() must be public, non-static and accept at most one payload parameter: ' . $discovered->class,
                    $discovered->file,
                    $discovered->line,
                );
            }

            $constructor = $reflection->getConstructor();
            if ($constructor !== null) {
                if (!$constructor->isPublic()) {
                    $this->diagnostics->error(
                        '#[ParallelTask] constructor must be public: ' . $discovered->class,
                        $discovered->file,
                        $discovered->line,
                        'workers instantiate tasks with zero arguments via new $taskClass()',
                    );
                }
                foreach ($constructor->getParameters() as $parameter) {
                    if (!$parameter->isOptional()) {
                        $this->diagnostics->error(
                            sprintf(
                                '#[ParallelTask] %s has required constructor parameter $%s; workers instantiate tasks with no arguments',
                                $discovered->class,
                                $parameter->getName(),
                            ),
                            $discovered->file,
                            $discovered->line,
                            'pass inputs through __invoke($payload) instead of constructor arguments',
                        );
                        continue;
                    }
                    $type = $parameter->getType();
                    if ($type !== null && !$this->isTransferableType($type)) {
                        $this->diagnostics->error(
                            sprintf(
                                '#[ParallelTask] %s has non-transferable optional constructor parameter $%s',
                                $discovered->class,
                                $parameter->getName(),
                            ),
                            $discovered->file,
                            $discovered->line,
                            'remove request-scoped or stateful dependencies from parallel tasks',
                        );
                    }
                }
            }

            foreach ($invoke->getParameters() as $parameter) {
                $type = $parameter->getType();
                if ($type !== null && !$this->isTransferableType($type)) {
                    $this->diagnostics->error(
                        sprintf(
                            '#[ParallelTask] %s::__invoke() parameter $%s is not safely transferable across threads/processes',
                            $discovered->class,
                            $parameter->getName(),
                        ),
                        $discovered->file,
                        $discovered->line,
                        'use scalars, arrays, backed enums, DateTimeImmutable, or readonly DTOs',
                    );
                }
            }

            $returnType = $invoke->getReturnType();
            if ($returnType !== null && !$this->isTransferableType($returnType, allowVoid: true)) {
                $this->diagnostics->error(
                    sprintf(
                        '#[ParallelTask] %s::__invoke() return type is not safely transferable across threads/processes',
                        $discovered->class,
                    ),
                    $discovered->file,
                    $discovered->line,
                    'return scalars, arrays, backed enums, DateTimeImmutable, or readonly DTOs',
                );
            }
        }
    }

    /** @param array<string, true> $visited */
    private function isTransferableType(?\ReflectionType $type, bool $allowVoid = false, array &$visited = []): bool
    {
        if ($type === null) {
            return true;
        }
        if ($type instanceof \ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if (!$this->isTransferableType($member, $allowVoid, $visited)) {
                    return false;
                }
            }

            return true;
        }
        if ($type instanceof \ReflectionIntersectionType) {
            return false;
        }
        if (!$type instanceof \ReflectionNamedType) {
            return false;
        }

        $name = $type->getName();
        if ($type->isBuiltin()) {
            return match ($name) {
                'int', 'float', 'string', 'bool', 'array', 'null', 'false', 'true', 'mixed' => true,
                'void' => $allowVoid,
                default => false,
            };
        }

        if ($name === \DateTimeImmutable::class || is_a($name, \BackedEnum::class, true)) {
            return true;
        }

        if (class_exists($name)) {
            $class = new ReflectionClass($name);
            if ($class->isReadOnly()) {
                if (isset($visited[$name])) {
                    return true;
                }
                $visited[$name] = true;
                foreach ($class->getProperties() as $property) {
                    if ($property->isStatic()) {
                        continue;
                    }
                    if (!$this->isTransferableType($property->getType(), false, $visited)) {
                        return false;
                    }
                }

                return true;
            }
        }

        return false;
    }

    private function buildUrls(): void
    {
        $urls = [];
        foreach ($this->graph->routes as $route) {
            if ($route->name === null) {
                continue;
            }
            $params = [];
            foreach ($route->params as $param) {
                $params[$param->name] = ['optional' => $param->optional];
                if ($param->hasDefault) {
                    $params[$param->name]['default'] = $param->default;
                }
            }
            $template = preg_replace('/\{([A-Za-z_][A-Za-z0-9_]*)(?::[A-Za-z]+(?:\([^)]*\))?)?(\?)?(?:=[^}]*)?\}/', '{$1}', $route->path);
            $urls[] = new UrlDefinition($route->name, (string) $template, $params);
        }
        usort($urls, static fn (UrlDefinition $a, UrlDefinition $b): int => $a->name <=> $b->name);
        $this->graph->urls = $urls;
    }

    private function sortRoutes(): void
    {
        usort($this->graph->routes, static fn (RouteDefinition $a, RouteDefinition $b): int => [$a->method, $a->path, $a->controller, $a->handler] <=> [$b->method, $b->path, $b->controller, $b->handler]);
        foreach ($this->graph->routes as $index => $route) {
            $route->id = $index + 1;
        }
    }

    /** @return list<ReflectionParameter> */
    private function constructorParameters(ServiceDefinition $service): array
    {
        $reflection = new ReflectionClass($service->class);
        $constructor = $reflection->getConstructor();

        return $constructor === null ? [] : $constructor->getParameters();
    }

    private function parameterClass(ReflectionParameter $parameter): ?string
    {
        $type = $parameter->getType();
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        return $type->getName();
    }

    private function isDtoClass(string $class): bool
    {
        if (isset($this->graph->services[$class])) {
            return false;
        }
        if (!$this->classExists($class) || !class_exists($class)) {
            return false;
        }
        $reflection = new ReflectionClass($class);
        if ($reflection->isInterface() || $reflection->isAbstract() || $reflection->isEnum()) {
            return false;
        }
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return false;
        }
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isPromoted()) {
                return true;
            }
        }

        return false;
    }

    /** @phpstan-assert-if-true class-string<\BackedEnum> $class */
    private function isBackedEnum(string $class): bool
    {
        return enum_exists($class) && is_subclass_of($class, \BackedEnum::class);
    }

    private function enumBackingType(string $class): ?string
    {
        if (!$this->isBackedEnum($class)) {
            return null;
        }
        $type = (new \ReflectionEnum($class))->getBackingType();

        return $type instanceof ReflectionNamedType ? $type->getName() : null;
    }

    private function defaultMatchesType(mixed $value, string $type, ?string $enum): bool
    {
        if ($enum !== null) {
            return $value instanceof $enum;
        }

        return match ($type) {
            'string' => is_string($value),
            'int' => is_int($value),
            'float' => is_int($value) || is_float($value),
            'bool' => is_bool($value),
            'array' => is_array($value),
            default => false,
        };
    }

    /** @phpstan-assert-if-true class-string $class */
    private function classExists(string $class): bool
    {
        try {
            return class_exists($class) || interface_exists($class) || enum_exists($class);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @template T of object
     * @param ReflectionClass<object>|ReflectionMethod|ReflectionParameter $reflection
     * @param class-string<T> $class
     * @return T|null
     */
    private function attribute(ReflectionClass|ReflectionMethod|ReflectionParameter $reflection, string $class): ?object
    {
        $attributes = $reflection->getAttributes($class);
        if ($attributes === []) {
            return null;
        }
        try {
            return $attributes[0]->newInstance();
        } catch (Throwable $error) {
            $file = $reflection instanceof ReflectionClass || $reflection instanceof ReflectionMethod ? ($reflection->getFileName() ?: null) : null;
            $line = $reflection instanceof ReflectionClass || $reflection instanceof ReflectionMethod ? ($reflection->getStartLine() ?: null) : null;
            $this->diagnostics->error('invalid #[' . TypeName::short($class) . ']: ' . $error->getMessage(), $file, $line);

            return null;
        }
    }

    private function runGenerators(): void
    {
        $generators = $this->config['generators'] ?? [];
        if ($generators === []) {
            return;
        }
        if (!is_array($generators)) {
            $this->diagnostics->error('config generators must be a list of generator class names');

            return;
        }

        $coreArtifacts = [
            'var/cache/stride/app.php', 'var/cache/stride/routes.json',
            'var/cache/stride/manifest.php', 'var/cache/stride/preload.php',
        ];
        $context = new GeneratorContext(
            root: rtrim($this->root, '/'),
            config: $this->config,
            discovered: array_values($this->graph->discovered),
            diagnostics: $this->diagnostics,
            serviceTypes: $this->graph->workerServiceTypes(),
        );

        foreach ($generators as $generatorClass) {
            if (!is_string($generatorClass) || !$this->classExists($generatorClass) || !is_a($generatorClass, Generator::class, true)) {
                $this->diagnostics->error(
                    'configured generator is not a loadable Stride\\Compiler\\Generator: ' . (is_string($generatorClass) ? $generatorClass : get_debug_type($generatorClass)),
                );

                continue;
            }
            try {
                $files = (new $generatorClass())->generate($context);
            } catch (Throwable $error) {
                $this->diagnostics->error('generator ' . $generatorClass . ' failed: ' . $error->getMessage());

                continue;
            }
            foreach ($files as $path => $contents) {
                if (!is_string($path)) {
                    $this->diagnostics->error(
                        'generator ' . $generatorClass . ' produced an invalid artifact path: expected string, got ' . get_debug_type($path),
                    );

                    continue;
                }
                if (!is_string($contents)) {
                    $this->diagnostics->error(
                        'generator ' . $generatorClass . ' produced an invalid artifact for ' . $path . ': expected string, got ' . get_debug_type($contents),
                    );

                    continue;
                }
                if (!GeneratedArtifacts::isSafePath($path) || in_array($path, $coreArtifacts, true)) {
                    $this->diagnostics->error('generator ' . $generatorClass . ' produced an invalid artifact path: ' . $path);

                    continue;
                }
                if (isset($this->generatedArtifacts[$path])) {
                    $this->diagnostics->error('two generators produced the same artifact: ' . $path);

                    continue;
                }
                $this->generatedArtifacts[$path] = $contents;
            }
        }

        // Classes defined by generator outputs (e.g. a generated ORM client
        // living in a scanned source path) must not enter the graph: that
        // would make the manifest change between the first build and every
        // later build. The files still autoload normally at runtime.
        if ($this->generatedArtifacts !== []) {
            $generatedFiles = [];
            foreach (array_keys($this->generatedArtifacts) as $path) {
                $real = realpath(rtrim($this->root, '/') . '/' . $path);
                if (is_string($real)) {
                    $generatedFiles[$real] = true;
                }
            }
            if ($generatedFiles !== []) {
                foreach ($this->graph->discovered as $class => $discovered) {
                    $real = realpath($discovered->file);
                    if (is_string($real) && isset($generatedFiles[$real])) {
                        unset($this->graph->discovered[$class]);
                    }
                }
            }
        }
    }

    private function result(): CompilationResult
    {
        $hash = substr(sha1($this->graph->root), 0, 8);
        $namespace = rtrim($this->graph->appNamespace, '\\') . '\\Generated\\G' . $hash;
        $appClass = $namespace . '\\CompiledApp';

        if ($this->diagnostics->hasErrors()) {
            return new CompilationResult(
                graph: $this->graph,
                diagnostics: $this->diagnostics,
                namespace: $namespace,
                appClass: $appClass,
                appFile: '',
                routesJson: '',
                manifestFile: '',
                preloadFile: '',
                extraArtifacts: $this->generatedArtifacts,
            );
        }

        [$appFile, $routesJson, $manifestFile, $preloadFile] = (new CodeGenerator($this->graph))->generate($namespace, $appClass);

        return new CompilationResult(
            graph: $this->graph,
            diagnostics: $this->diagnostics,
            namespace: $namespace,
            appClass: $appClass,
            appFile: $appFile,
            routesJson: $routesJson,
            manifestFile: $manifestFile,
            preloadFile: $preloadFile,
            extraArtifacts: $this->generatedArtifacts,
        );
    }
}
