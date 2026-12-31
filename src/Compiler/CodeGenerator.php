<?php

declare(strict_types=1);

namespace Stride\Compiler;

use Stride\Version\Version;
use UnitEnum;

final class CodeGenerator
{
    /** Internal tree keys never collide with a URL segment. */
    private const PARAM_KEY = "\0@";
    private const ROUTE_KEY = "\0route";

    /** @var array<string, string> */
    private array $serviceProperties = [];

    /** @var array<string, string> */
    private array $validatorClasses = [];

    /** @var array<string, string> */
    private array $validatorProperties = [];

    /** @var array<string, string> */
    private array $serializerMethods = [];

    /** @var array<string, string> "interface|impl" => generated proxy class short name */
    private array $proxyClasses = [];

    /** @var array<string, string> "interface|impl" => local variable name in create() */
    private array $proxyVariables = [];

    /** @var array<string, bool> controller class => constructed on first use */
    private array $lazyControllers = [];

    public function __construct(private readonly Graph $graph) {}

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    public function generate(string $namespace, string $appClass): array
    {
        $this->assignNames();

        $app = $this->generateApp($namespace, $appClass);
        $routesJson = $this->generateRoutesJson();
        $manifest = $this->generateManifest($namespace, $appClass);
        $preload = <<<'PHP'
<?php

declare(strict_types=1);

// opcache.preload runs before the app, so it has to find the autoloader itself
$root = dirname(__DIR__, 3);
$autoload = getenv('STRIDE_AUTOLOAD');
if (is_string($autoload) && $autoload !== '' && is_file($autoload)) {
    require $autoload;
} elseif (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} elseif (is_file(dirname($root) . '/src/autoload.php')) {
    require dirname($root) . '/src/autoload.php';
} else {
    return;
}

require_once __DIR__ . '/app.php';

PHP;

        return [$app, $routesJson, $manifest, $preload];
    }

    private function assignNames(): void
    {
        $used = ['config' => true, 'urls' => true, 'pipelines' => true];
        $services = $this->graph->services;
        ksort($services);
        foreach ($services as $service) {
            $name = TypeName::property($service->class);
            $base = $name;
            $suffix = 2;
            while (isset($used[$name])) {
                $name = $base . $suffix;
                $suffix++;
            }
            $used[$name] = true;
            $this->serviceProperties[$service->class] = $name;
        }

        $dtos = $this->graph->dtos;
        ksort($dtos);
        foreach ($dtos as $dto) {
            $classBase = TypeName::short($dto->class) . 'Validator';
            $class = $classBase;
            $suffix = 2;
            while (in_array($class, $this->validatorClasses, true)) {
                $class = $classBase . $suffix;
                $suffix++;
            }
            $this->validatorClasses[$dto->class] = $class;

            $property = lcfirst($class);
            $base = $property;
            $suffix = 2;
            while (isset($used[$property])) {
                $property = $base . $suffix;
                $suffix++;
            }
            $used[$property] = true;
            $this->validatorProperties[$dto->class] = $property;

            $methodBase = 'serialize' . TypeName::short($dto->class);
            $method = lcfirst($methodBase);
            $suffix = 2;
            while (in_array($method, $this->serializerMethods, true)) {
                $method = lcfirst($methodBase) . $suffix;
                $suffix++;
            }
            $this->serializerMethods[$dto->class] = $method;
        }

        foreach ($this->graph->services as $class => $service) {
            if ($this->isLazyController($service)) {
                $this->lazyControllers[$class] = true;
            }
        }

        $usedClasses = array_values($this->validatorClasses);
        $usedVariables = array_values($this->serviceProperties);
        foreach ($this->graph->services as $service) {
            foreach ($service->dependencies as $dependency) {
                if (!$dependency->proxy) {
                    continue;
                }
                $key = $dependency->type . '|' . $dependency->target;
                if (isset($this->proxyClasses[$key])) {
                    continue;
                }
                $base = 'Proxy' . TypeName::short($dependency->target);
                $name = $base;
                $suffix = 2;
                while (in_array($name, $usedClasses, true)) {
                    $name = $base . $suffix;
                    $suffix++;
                }
                $usedClasses[] = $name;
                $this->proxyClasses[$key] = $name;

                $variableBase = 'lazyProxy' . TypeName::short($dependency->target);
                $variable = $variableBase;
                $suffix = 2;
                while (in_array($variable, $usedVariables, true)) {
                    $variable = $variableBase . $suffix;
                    $suffix++;
                }
                $usedVariables[] = $variable;
                $this->proxyVariables[$key] = $variable;
            }
        }
    }

    /**
     * Route middleware consuming request-scoped providers is constructed per
     * request inside the generated pipeline builder, never at boot.
     */
    private function isRequestScopeMiddleware(ServiceDefinition $service): bool
    {
        if (!is_a($service->class, \Stride\Http\MiddlewareInterface::class, true)) {
            return false;
        }
        foreach ($service->dependencies as $dependency) {
            $target = $this->graph->services[$dependency->target] ?? null;
            if ($target !== null && !$target->isWorker()) {
                return true;
            }
        }

        return false;
    }

    private function routeNeedsScope(RouteDefinition $route): bool
    {
        foreach ($route->middleware as $middleware) {
            $service = $this->graph->services[$middleware] ?? null;
            if ($service !== null && $this->isRequestScopeMiddleware($service)) {
                return true;
            }
        }

        return false;
    }

    private function isLazyController(ServiceDefinition $service): bool
    {
        if ($service->kind !== 'controller') {
            return false;
        }
        foreach ($service->dependencies as $dependency) {
            $target = $this->graph->services[$dependency->target] ?? null;
            if ($target !== null && $target->isWorker() && $target->lazy) {
                return true;
            }
        }

        return false;
    }

    private function generateApp(string $namespace, string $appClass): string
    {
        $shortClass = TypeName::short($appClass);
        $services = $this->graph->services;
        ksort($services);
        $order = $this->constructionOrder();

        $lines = [];
        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = 'declare(strict_types=1);';
        $lines[] = '';
        $lines[] = '// generated by stride build; edit the source, not this file';
        $lines[] = 'namespace ' . $namespace . ';';
        $lines[] = '';
        $lines[] = 'use Stride\\Config\\Config;';
        $lines[] = 'use Stride\\Http\\Request;';
        $lines[] = 'use Stride\\Http\\Response;';
        $lines[] = 'use Stride\\Http\\Urls;';
        $lines[] = '';
        $lines[] = 'final class ' . $shortClass . ' extends \\Stride\\Kernel\\AppRuntime';
        $lines[] = '{';

        foreach ($this->graph->routes as $route) {
            $lines[] = '    public const ROUTE_' . $route->id . ' = ' . $route->id . ';';
        }
        if ($this->graph->routes !== []) {
            $lines[] = '';
        }

        $lines[] = '    /** @var array<string, array<string, int>> */';
        $lines[] = '    private const ROUTE_STATIC = ' . $this->export($this->buildStaticMap()) . ';';
        $lines[] = '';
        $lines[] = '    /** @var array<string, array<string, mixed>> */';
        $lines[] = '    private const ROUTE_TREE = ' . $this->export($this->buildTree()) . ';';
        $lines[] = '';
        $lines[] = '    /** @var array<int, array<string, mixed>> */';
        $lines[] = '    private const ROUTE_TABLE = ' . $this->export($this->buildRouteTable()) . ';';
        $lines[] = '';
        $lines[] = '    /** @var array<string, array{path: string, params: array<string, array{optional: bool, default?: mixed}>}> */';
        $lines[] = '    private const URLS = ' . $this->export($this->buildUrlTable()) . ';';
        $lines[] = '';
        $lines[] = '    /** @var array<int, \\Closure> per-route middleware pipelines, built once */';
        $lines[] = '    private array $pipelines = [];';

        foreach ($services as $service) {
            if ($service->isWorker() && $service->lazy) {
                $lines[] = '';
                $lines[] = '    private ?\\' . $service->class . ' $' . $this->serviceProperties[$service->class] . ' = null;';
            }
            if (isset($this->lazyControllers[$service->class]) || $this->isRequestScopeMiddleware($service)) {
                $lines[] = '';
                $lines[] = '    private ?\\' . $service->class . ' $' . $this->serviceProperties[$service->class] . ' = null;';
            }
        }
        foreach ($this->graph->dtos as $dto) {
            $lines[] = '';
            $lines[] = '    private readonly \\' . $namespace . '\\' . $this->validatorClasses[$dto->class] . ' $' . $this->validatorProperties[$dto->class] . ';';
        }

        $lines[] = '';
        $constructorParameters = ['        private readonly Config $config', '        private readonly Urls $urls'];
        foreach ($order as $service) {
            $constructorParameters[] = '        private readonly \\' . $service->class . ' $' . $this->serviceProperties[$service->class];
        }
        $lines[] = '    public function __construct(';
        $lines[] = implode(",\n", $constructorParameters);
        $lines[] = '    ) {';
        foreach ($this->graph->dtos as $dto) {
            $lines[] = '        $this->' . $this->validatorProperties[$dto->class] . ' = new \\' . $namespace . '\\' . $this->validatorClasses[$dto->class] . '();';
        }
        $lines[] = '    }';
        $lines[] = '';

        $lines[] = '    public static function create(array $configValues): self';
        $lines[] = '    {';
        $lines[] = '        $config = new Config($configValues);';
        $lines[] = '        $urls = new Urls(self::URLS);';
        if ($this->proxyClasses !== []) {
            $lines[] = '        $app = null;';
            foreach ($this->proxyClasses as $key => $proxyClass) {
                [, $impl] = explode('|', $key);
                $getter = 'get' . ucfirst($this->serviceProperties[$impl]);
                $lines[] = '        $' . $this->proxyVariables[$key] . ' = new \\' . $namespace . '\\' . $proxyClass
                    . '(static function () use (&$app): \\' . $impl . ' {';
                $lines[] = '            return $app->' . $getter . '();';
                $lines[] = '        });';
            }
            $lines[] = '';
        }
        foreach ($order as $service) {
            $lines[] = '        $' . $this->serviceProperties[$service->class] . ' = ' . $this->constructorExpression($service, 'factory') . ';';
        }
        $arguments = ['$config', '$urls'];
        foreach ($order as $service) {
            $arguments[] = '$' . $this->serviceProperties[$service->class];
        }
        $lines[] = '';
        if ($this->proxyClasses !== []) {
            $lines[] = '        $app = new self(' . implode(', ', $arguments) . ');';
            $lines[] = '        return $app;';
        } else {
            $lines[] = '        return new self(' . implode(', ', $arguments) . ');';
        }
        $lines[] = '    }';
        $lines[] = '';

        $lines[] = '    public function router(): \\Stride\\Kernel\\Router';
        $lines[] = '    {';
        $lines[] = '        return new \\Stride\\Kernel\\Router(self::ROUTE_STATIC, self::ROUTE_TREE, self::ROUTE_TABLE, ' . var_export($this->graph->engine, true) . ');';
        $lines[] = '    }';
        $lines[] = '';

        $lines[] = '    /** @return list<\\Stride\\Http\\MiddlewareInterface> */';
        $lines[] = '    public function globalMiddleware(): array';
        $lines[] = '    {';
        $global = [];
        foreach ($this->graph->globalMiddleware as $middleware) {
            if (isset($this->serviceProperties[$middleware])) {
                $global[] = '$this->' . $this->serviceProperties[$middleware];
            }
        }
        $lines[] = '        return [' . implode(', ', $global) . '];';
        $lines[] = '    }';
        $lines[] = '';

        $lines[] = '    public function exceptionHandler(): ?\\Stride\\Http\\ExceptionHandler';
        $lines[] = '    {';
        if ($this->graph->exceptionHandler !== null && isset($this->serviceProperties[$this->graph->exceptionHandler])) {
            $lines[] = '        return $this->' . $this->serviceProperties[$this->graph->exceptionHandler] . ';';
        } else {
            $lines[] = '        return null;';
        }
        $lines[] = '    }';
        $lines[] = '';

        $lines[] = '    public function resolveService(string $id): object';
        $lines[] = '    {';
        $lines[] = '        return match ($id) {';
        foreach ($this->graph->workerServiceTypes() as $type => $implementation) {
            if ($implementation === \Stride\Config\Config::class) {
                $getter = '$this->config';
            } else {
                $service = $this->graph->services[$implementation];
                $property = $this->serviceProperties[$implementation];
                $getter = $service->lazy || isset($this->lazyControllers[$implementation])
                    ? '$this->get' . ucfirst($property) . '()'
                    : '$this->' . $property;
            }
            $lines[] = '            \\' . $type . '::class => ' . $getter . ',';
        }
        $lines[] = '            default => throw new \\InvalidArgumentException(\'Service is not available in the compiled application: \' . $id),';
        $lines[] = '        };';
        $lines[] = '    }';
        $lines[] = '';

        $lines[] = '    /** @return list<\\Stride\\Scheduler\\ScheduleTask> */';
        $lines[] = '    public function scheduledTasks(): array';
        $lines[] = '    {';
        $lines[] = '        return [';
        foreach ($this->graph->scheduledMethods as $scheduled) {
            $service = $this->graph->services[$scheduled->provider];
            $property = $this->serviceProperties[$scheduled->provider];
            $provider = $service->lazy ? '$this->get' . ucfirst($property) . '()' : '$this->' . $property;
            $arguments = $scheduled->acceptsContext ? '$context' : '';
            $lines[] = '            new \\Stride\\Scheduler\\ScheduleTask(';
            $lines[] = '                id: ' . var_export($scheduled->id(), true) . ',';
            $lines[] = '                expression: ' . var_export($scheduled->expression, true) . ',';
            $lines[] = '                handler: function (\\Stride\\Scheduler\\ScheduleRunContext $context): void {';
            $lines[] = '                    ' . $provider . '->' . $scheduled->method . '(' . $arguments . ');';
            $lines[] = '                },';
            $lines[] = '            ),';
        }
        $lines[] = '        ];';
        $lines[] = '    }';
        $lines[] = '';

        if (isset($this->graph->services[\Stride\Events\EventBus::class])) {
            $lines[] = '    public function eventBus(): \\Stride\\Events\\EventBus';
            $lines[] = '    {';
            $lines[] = '        return $this->' . $this->serviceProperties[\Stride\Events\EventBus::class] . ';';
            $lines[] = '    }';
            $lines[] = '';
        }
        if (isset($this->graph->services[\Stride\Events\CommandBus::class])) {
            $lines[] = '    public function commandBus(): \\Stride\\Events\\CommandBus';
            $lines[] = '    {';
            $lines[] = '        return $this->' . $this->serviceProperties[\Stride\Events\CommandBus::class] . ';';
            $lines[] = '    }';
            $lines[] = '';
        }
        if (isset($this->graph->services[\Stride\Events\QueryBus::class])) {
            $lines[] = '    public function queryBus(): \\Stride\\Events\\QueryBus';
            $lines[] = '    {';
            $lines[] = '        return $this->' . $this->serviceProperties[\Stride\Events\QueryBus::class] . ';';
            $lines[] = '    }';
            $lines[] = '';
        }

        $lines[] = '    public function dispatch(int $route, Request $request, array $params): Response';
        $lines[] = '    {';
        $lines[] = '        return match ($route) {';
        foreach ($this->graph->routes as $route) {
            $lines[] = '            self::ROUTE_' . $route->id . ' => $this->handle' . $route->id . '($request, $params),';
        }
        $lines[] = '            default => throw new \\LogicException(\'unreachable route\'),';
        $lines[] = '        };';
        $lines[] = '    }';

        foreach ($this->graph->routes as $route) {
            $lines[] = '';
            $lines[] = $this->generateRouteMethods($route);
        }

        foreach ($services as $service) {
            if ($service->isWorker() && $service->lazy) {
                $lines[] = '';
                $lines[] = $this->generateLazyGetter($service);
            }
            if (isset($this->lazyControllers[$service->class])) {
                $lines[] = '';
                $lines[] = $this->generateLazyGetter($service);
            }
            if (!$service->isWorker()) {
                $lines[] = '';
                $lines[] = $this->generateScopeGetter($service);
            }
        }

        foreach ($this->graph->dtos as $dto) {
            if (isset($this->serializerMethods[$dto->class])) {
                $lines[] = '';
                $lines[] = $this->generateSerializer($dto);
            }
        }

        $lines[] = '}';

        foreach ($this->graph->dtos as $dto) {
            $lines[] = '';
            $lines[] = $this->generateValidator($dto, $namespace);
        }

        foreach ($this->proxyClasses as $key => $proxyClass) {
            [$interface, $impl] = explode('|', $key);
            $lines[] = '';
            $lines[] = $this->generateProxyClass($interface, $impl, $proxyClass);
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /** @return list<ServiceDefinition> */
    private function constructionOrder(): array
    {
        $visited = [];
        $order = [];

        $visit = function (string $class) use (&$visit, &$visited, &$order): void {
            if (isset($visited[$class])) {
                return;
            }
            $visited[$class] = true;
            $service = $this->graph->services[$class] ?? null;
            if ($service === null) {
                return;
            }
            foreach ($service->dependencies as $dependency) {
                if ($dependency->kind !== 'service' || $dependency->target === '') {
                    continue;
                }
                $target = $this->graph->services[$dependency->target] ?? null;
                if ($target === null || !$target->isWorker() || $target->lazy) {
                    continue;
                }
                $visit($target->class);
            }
            // lazy controllers are built on first use; their eager
            // dependencies above are still constructed at boot
            if (!isset($this->lazyControllers[$service->class]) && !$this->isRequestScopeMiddleware($service)) {
                $order[] = $service;
            }
        };

        $services = $this->graph->services;
        ksort($services);
        foreach ($services as $service) {
            if ($service->isWorker() && !$service->lazy) {
                $visit($service->class);
            }
        }

        return $order;
    }

    private function constructorExpression(ServiceDefinition $service, string $context): string
    {
        if ($service->class === \Stride\Events\EventBus::class) {
            $listeners = [];
            foreach ($this->graph->eventListeners as $event => $entries) {
                $items = [];
                foreach ($entries as $entry) {
                    $property = $this->serviceProperties[$entry['listener']] ?? null;
                    if ($property !== null) {
                        $items[] = "['listener' => $" . $property . ", 'priority' => " . (int) $entry['priority'] . ']';
                    }
                }
                if ($items !== []) {
                    $listeners[] = var_export($event, true) . ' => [' . implode(', ', $items) . ']';
                }
            }

            return 'new \\' . $service->class . '([' . implode(', ', $listeners) . '])';
        }

        if ($service->class === \Stride\Events\CommandBus::class) {
            $handlers = [];
            foreach ($this->graph->commandHandlers as $command => $handler) {
                $property = $this->serviceProperties[$handler] ?? null;
                if ($property !== null) {
                    $handlers[] = var_export($command, true) . ' => $' . $property;
                }
            }

            return 'new \\' . $service->class . '([' . implode(', ', $handlers) . '])';
        }

        if ($service->class === \Stride\Events\QueryBus::class) {
            $handlers = [];
            foreach ($this->graph->queryHandlers as $query => $handler) {
                $property = $this->serviceProperties[$handler] ?? null;
                if ($property !== null) {
                    $handlers[] = var_export($query, true) . ' => $' . $property;
                }
            }

            return 'new \\' . $service->class . '([' . implode(', ', $handlers) . '])';
        }

        $arguments = [];
        foreach ($service->dependencies as $dependency) {
            $arguments[] = $dependency->parameter . ': ' . $this->dependencyExpression($dependency, $context);
        }

        return 'new \\' . $service->class . '(' . implode(', ', $arguments) . ')';
    }

    private function dependencyExpression(Dependency $dependency, string $context): string
    {
        if ($dependency->kind === 'config') {
            return $context === 'factory' ? '$config' : '$this->config';
        }
        if ($dependency->kind === 'urls') {
            return $context === 'factory' ? '$urls' : '$this->urls';
        }
        if ($dependency->kind === 'request') {
            return '$request';
        }
        if ($dependency->kind === 'null') {
            return 'null';
        }
        if ($dependency->proxy && $context === 'factory') {
            $variable = $this->proxyVariables[$dependency->type . '|' . $dependency->target] ?? null;
            if ($variable !== null) {
                return '$' . $variable;
            }
        }

        $target = $this->graph->services[$dependency->target] ?? null;
        if ($target === null) {
            return 'null';
        }
        if ($context === 'factory') {
            return '$' . $this->serviceProperties[$target->class];
        }
        if ($target->isWorker()) {
            if ($target->lazy) {
                return '$this->get' . ucfirst($this->serviceProperties[$target->class]) . '()';
            }

            return '$this->' . $this->serviceProperties[$target->class];
        }

        return '$this->scope' . ucfirst($this->serviceProperties[$target->class]) . '($scope, $request)';
    }

    /**
     * Forwarding proxy for one lazy implementation behind an interface. The
     * real provider is built by the factory closure on first method call;
     * parameters, defaults and return types mirror the interface exactly
     * (no `__call` erasure), generated in the compiler from reflection.
     */
    private function generateProxyClass(string $interface, string $impl, string $proxyClass): string
    {
        if (!interface_exists($interface)) {
            return 'final class ' . $proxyClass . ' implements \\' . $interface . "\n{\n}";
        }
        $reflection = new \ReflectionClass($interface);
        $lines = [];
        $lines[] = 'final class ' . $proxyClass . ' implements \\' . $interface;
        $lines[] = '{';
        $lines[] = '    public function __construct(private readonly \\Closure $factory) {}';
        $lines[] = '';
        $lines[] = '    private function real(): \\' . $impl;
        $lines[] = '    {';
        $lines[] = '        return ($this->factory)();';
        $lines[] = '    }';

        foreach ($reflection->getMethods() as $method) {
            if ($method->isStatic()) {
                continue;
            }
            $lines[] = '';
            $context = $method->getDeclaringClass();
            $parameters = [];
            $arguments = [];
            foreach ($method->getParameters() as $parameter) {
                $rendered = '';
                if ($parameter->getType() !== null) {
                    $rendered .= $this->renderProxyType($parameter->getType(), $context) . ' ';
                }
                if ($parameter->isPassedByReference()) {
                    $rendered .= '&';
                }
                if ($parameter->isVariadic()) {
                    $rendered .= '...';
                }
                $rendered .= '$' . $parameter->getName();
                if (!$parameter->isVariadic() && $parameter->isDefaultValueAvailable()) {
                    $rendered .= ' = ' . $this->proxyDefault($parameter);
                }
                $parameters[] = $rendered;
                $arguments[] = ($parameter->isVariadic() ? '...' : '') . '$' . $parameter->getName();
            }

            $returnType = $method->getReturnType();
            $signature = '    public function ' . ($method->returnsReference() ? '&' : '') . $method->getName()
                . '(' . implode(', ', $parameters) . ')';
            if ($returnType !== null) {
                $signature .= ': ' . $this->renderProxyType($returnType, $context);
            }
            $lines[] = $signature;
            $lines[] = '    {';
            $isVoid = $returnType instanceof \ReflectionNamedType && $returnType->getName() === 'void';
            $call = '$this->real()->' . $method->getName() . '(' . implode(', ', $arguments) . ')';
            if ($isVoid) {
                $lines[] = '        ' . $call . ';';
            } elseif ($method->returnsReference()) {
                $lines[] = '        return ' . $call . ';';
            } else {
                $lines[] = '        return ' . $call . ';';
            }
            $lines[] = '    }';
        }

        $lines[] = '}';

        return implode("\n", $lines);
    }

    /** @param \ReflectionClass<object> $context */
    private function renderProxyType(\ReflectionType $type, \ReflectionClass $context, bool $inUnion = false): string
    {
        if ($type instanceof \ReflectionNamedType) {
            $name = $type->getName();
            if ($name === 'self') {
                $name = $context->getName();
            } elseif ($name === 'parent') {
                $parent = $context->getParentClass();
                $name = $parent === false ? $name : $parent->getName();
            }
            $rendered = $type->isBuiltin() ? $name : '\\' . ltrim($name, '\\');
            if ($type->allowsNull() && $name !== 'mixed' && $name !== 'null') {
                return '?' . $rendered;
            }

            return $rendered;
        }
        if ($type instanceof \ReflectionUnionType) {
            return implode('|', array_map(fn (\ReflectionType $inner): string => $this->renderProxyType($inner, $context, true), $type->getTypes()));
        }
        if ($type instanceof \ReflectionIntersectionType) {
            $parts = array_map(fn (\ReflectionType $inner): string => $this->renderProxyType($inner, $context), $type->getTypes());
            $joined = implode('&', $parts);

            return $inUnion ? '(' . $joined . ')' : $joined;
        }

        return 'mixed';
    }

    private function proxyDefault(\ReflectionParameter $parameter): string
    {
        $default = $parameter->getDefaultValue();
        if ($default instanceof UnitEnum) {
            return '\\' . $default::class . '::' . $default->name;
        }

        return var_export($default, true);
    }

    private function generateLazyGetter(ServiceDefinition $service): string
    {
        $property = $this->serviceProperties[$service->class];
        $lines = [];
        $lines[] = '    private function get' . ucfirst($property) . '(): \\' . $service->class;
        $lines[] = '    {';
        $lines[] = '        return $this->' . $property . ' ??= ' . $this->constructorExpression($service, 'lazy') . ';';
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    private function generateScopeGetter(ServiceDefinition $service): string
    {
        $property = $this->serviceProperties[$service->class] ?? TypeName::property($service->class);
        $lines = [];
        $lines[] = '    private function scope' . ucfirst($property) . '(array &$scope, Request $request): \\' . $service->class;
        $lines[] = '    {';
        $lines[] = '        if (isset($scope[\\' . $service->class . '::class])) {';
        $lines[] = '            return $scope[\\' . $service->class . '::class];';
        $lines[] = '        }';
        $lines[] = '';
        if (is_a($service->class, \Stride\Http\RequestLifecycle::class, true)) {
            $lines[] = '        $instance = ' . $this->constructorExpression($service, 'scope') . ';';
            $lines[] = '        $instance->onRequest($request);';
            $lines[] = '        return $scope[\\' . $service->class . '::class] = $instance;';
        } else {
            $lines[] = '        return $scope[\\' . $service->class . '::class] = ' . $this->constructorExpression($service, 'scope') . ';';
        }
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    private function generateRouteMethods(RouteDefinition $route): string
    {
        $hasProviderBinding = false;
        foreach ($route->bindings as $binding) {
            if ($binding->kind === 'provider') {
                $hasProviderBinding = true;
                break;
            }
        }

        // inline zero-middleware routes to avoid closure and pipeline cache overhead
        if ($route->middleware === []) {
            $lines = [];
            $lines[] = '    private function handle' . $route->id . '(Request $request, array $params): Response';
            $lines[] = '    {';
            if ($hasProviderBinding) {
                $lines[] = '        $scope = [];';
            }
            $this->appendInvocationBody($lines, $route);
            $lines[] = '    }';

            return implode("\n", $lines);
        }

        $needsScope = $this->routeNeedsScope($route);
        $lines = [];
        $lines[] = '    private function handle' . $route->id . '(Request $request, array $params): Response';
        $lines[] = '    {';
        if ($needsScope) {
            // middleware with request-scoped dependencies is built per request
            // and shares the handler's scope array for this request only
            $lines[] = '        $scope = [];';
            $lines[] = '        $pipeline = $this->buildPipeline' . $route->id . '($scope, $request);';
        } else {
            $lines[] = '        $pipeline = $this->pipelines[' . $route->id . '] ??= $this->buildPipeline' . $route->id . '();';
        }
        $lines[] = '';
        $lines[] = '        return $pipeline($request, $params);';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    private function buildPipeline' . $route->id . '(' . ($needsScope ? 'array &$scope, Request $request' : '') . '): \\Closure';
        $lines[] = '    {';
        if ($needsScope) {
            foreach ($route->middleware as $middleware) {
                $service = $this->graph->services[$middleware] ?? null;
                if ($service !== null && $this->isRequestScopeMiddleware($service)) {
                    $lines[] = '        $__middleware_' . $this->serviceProperties[$middleware]
                        . ' = ' . $this->constructorExpression($service, 'scope') . ';';
                }
            }
            $lines[] = '        $next = function (Request $request, array $params) use (&$scope): Response {';
            $lines[] = '            return $this->invoke' . $route->id . '($request, $params, $scope);';
            $lines[] = '        };';
        } else {
            $lines[] = '        $next = function (Request $request, array $params): Response {';
            $lines[] = '            return $this->invoke' . $route->id . '($request, $params);';
            $lines[] = '        };';
        }
        foreach (array_reverse($route->middleware) as $middleware) {
            if (!isset($this->serviceProperties[$middleware])) {
                continue;
            }
            $scopedMiddleware = $needsScope && $this->isRequestScopeMiddleware($this->graph->services[$middleware]);
            $instance = $scopedMiddleware
                ? '$__middleware_' . $this->serviceProperties[$middleware]
                : '$this->' . $this->serviceProperties[$middleware];
            $use = $scopedMiddleware ? '$next, $__middleware_' . $this->serviceProperties[$middleware] : '$next';
            $lines[] = '        $next = function (Request $request, array $params) use (' . $use . '): Response {';
            $lines[] = '            return ' . $instance . '->handle($request, static fn (Request $request): Response => $next($request, $params));';
            $lines[] = '        };';
        }
        $lines[] = '';
        $lines[] = '        return $next;';
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    private function invoke' . $route->id . '(Request $request, array $params' . ($needsScope ? ', array &$scope' : '') . '): Response';
        $lines[] = '    {';
        if (!$needsScope && $hasProviderBinding) {
            $lines[] = '        $scope = [];';
        }
        $this->appendInvocationBody($lines, $route);
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    /** @param list<string> $lines */
    private function appendInvocationBody(array &$lines, RouteDefinition $route): void
    {
        foreach ($route->bindings as $binding) {
            $code = $this->bindingCode($binding);
            if ($code !== '') {
                foreach (explode("\n", $code) as $line) {
                    $lines[] = '        ' . $line;
                }
            }
        }

        $arguments = [];
        foreach ($route->bindings as $binding) {
            $arguments[] = $binding->parameter . ': $__stride_' . $binding->parameter;
        }
        $controllerProperty = $this->serviceProperties[$route->controller];
        $controller = isset($this->lazyControllers[$route->controller])
            ? '$this->get' . ucfirst($controllerProperty) . '()'
            : '$this->' . $controllerProperty;
        $call = $controller . '->' . $route->handler . '(' . implode(', ', $arguments) . ')';

        if ($route->throws === []) {
            $lines[] = '        $result = ' . $call . ';';
        } else {
            $lines[] = '        try {';
            $lines[] = '            $result = ' . $call . ';';
            foreach ($route->throws as $mapping) {
                $lines[] = '        } catch (\\' . $mapping->exception . ' $e) {';
                $lines[] = '            return $this->mappedError($e, ' . $mapping->status . ', ' . var_export($mapping->code, true) . ', ' . var_export($mapping->message, true) . ');';
            }
            $lines[] = '        }';
        }

        $lines[] = '';
        foreach (explode("\n", $this->finishCode($route)) as $line) {
            $lines[] = '        ' . $line;
        }
    }

    private function bindingCode(HandlerBinding $binding): string
    {
        $variable = '$__stride_' . $binding->parameter;
        if ($binding->kind === 'request') {
            return $variable . ' = $request;';
        }
        if ($binding->kind === 'route') {
            $name = var_export($binding->name, true);
            $default = $this->literal($binding->default);
            if ($binding->enum !== null) {
                return $variable . ' = $params[' . $name . '] ?? ' . $default . ";\n"
                    . 'if (' . $variable . ' !== null && !(' . $variable . ' instanceof \\' . $binding->enum . ')) {' . "\n"
                    . '    ' . $variable . ' = $this->enumValue((string) ' . $variable . ', \\' . $binding->enum . '::class);' . "\n"
                    . '    if (' . $variable . ' === null) {' . "\n"
                    . '        throw new \\Stride\\Http\\HttpException(404, \'Not found.\', \'not_found\');' . "\n"
                    . '    }' . "\n"
                    . '}';
            }
            if ($binding->type === 'int') {
                return $variable . ' = $params[' . $name . '] ?? ' . $default . ';' . "\n"
                    . 'if (' . $variable . ' !== null) {' . "\n"
                    . '    ' . $variable . ' = (int) ' . $variable . ';' . "\n"
                    . '}';
            }

            return $variable . ' = $params[' . $name . '] ?? ' . $default . ';' . "\n"
                . 'if (' . $variable . ' !== null) {' . "\n"
                . '    ' . $variable . ' = (string) ' . $variable . ';' . "\n"
                . '}';
        }
        if ($binding->kind === 'query') {
            return $variable . ' = $this->queryValue($request, ' . var_export($binding->name ?? $binding->parameter, true) . ', ' . var_export($binding->type, true) . ', ' . $this->literal($binding->default) . ', ' . (($binding->hasDefault || $binding->nullable) ? 'true' : 'false') . ', ' . ($binding->enum !== null ? '\\' . $binding->enum . '::class' : 'null') . ');';
        }
        if ($binding->kind === 'header') {
            return $variable . ' = $this->headerValue($request, ' . var_export($binding->name, true) . ', ' . ($binding->nullable ? 'true' : 'false') . ', ' . $this->literal($binding->default) . ', ' . ($binding->hasDefault ? 'true' : 'false') . ');';
        }
        if ($binding->kind === 'body') {
            $validate = '$this->' . $this->validatorProperties[(string) $binding->dto] . '->validate($request->json())';
            $prefix = '';
            if ($binding->name !== null) {
                $prefix = '$__strideBody = $request->json();' . "\n"
                    . '$__strideBody = is_array($__strideBody) && array_key_exists(' . var_export($binding->name, true) . ', $__strideBody) ? $__strideBody[' . var_export($binding->name, true) . '] : null;' . "\n";
                $validate = '$this->' . $this->validatorProperties[(string) $binding->dto] . '->validate($__strideBody)';
            }
            if ($binding->nullable || $binding->hasDefault) {
                if ($binding->name === null) {
                    $prefix = '$__strideBody = $request->json();' . "\n";
                    $validate = '$this->' . $this->validatorProperties[(string) $binding->dto] . '->validate($__strideBody)';
                }

                return $prefix . $variable . ' = $__strideBody === null ? ' . $this->literal($binding->default) . ' : ' . $validate . ';';
            }

            return $prefix . $variable . ' = ' . $validate . ';';
        }
        if ($binding->kind === 'query_dto') {
            return $variable . ' = $this->' . $this->validatorProperties[(string) $binding->dto] . '->validate($request->query, true, \'query\');';
        }
        if ($binding->kind === 'provider') {
            return $variable . ' = $this->scope' . ucfirst($this->serviceProperties[(string) $binding->provider]) . '($scope, $request);';
        }
        if ($binding->kind === 'default') {
            return $variable . ' = ' . $this->literal($binding->default) . ';';
        }

        return '';
    }

    private function finishCode(RouteDefinition $route): string
    {
        $contract = $route->response;
        $status = $contract === null ? 200 : $contract->status;
        $contentType = $contract?->contentType;
        $contentArgument = $contentType === null ? 'null' : var_export($contentType, true);

        $returnsResponse = $route->returnType !== null
            && is_a(ltrim($route->returnType, '?'), \Stride\Http\Response::class, true);

        if (!$returnsResponse && $contract !== null && $contract->shape !== null) {
            $method = $this->serializerMethods[$contract->shape] ?? null;
            if ($method !== null) {
                $lines = [];
                $lines[] = '$data = $result instanceof \\Stride\\Http\\Response ? $result : $this->' . $method . '($result);';
                $lines[] = '$response = $this->toResponse($data, ' . $status . ', ' . $contentArgument . ');';
            } else {
                $lines = ['$response = $this->toResponse($result, ' . $status . ', ' . $contentArgument . ');'];
            }
        } else {
            $lines = ['$response = $this->toResponse($result, ' . $status . ', ' . $contentArgument . ');'];
        }

        $headers = [];
        if ($route->cache !== null) {
            $headers['cache-control'] = ($route->cache->public ? 'public' : 'private') . ', max-age=' . $route->cache->maxAge;
        }
        if ($route->deprecated !== null) {
            $headers['deprecation'] = 'true';
            if ($route->deprecated->replacedBy !== null) {
                $headers['link'] = '<' . $route->deprecated->replacedBy . '>; rel="deprecation"';
            }
        }
        if ($headers !== []) {
            $lines[] = '$response = $this->applyHeaders($response, ' . $this->export($headers) . ');';
        }
        if ($route->cache !== null && $route->cache->etag) {
            $lines[] = '$response = $this->conditionalGet($request, $response);';
        }

        $lines[] = 'return $response;';

        return implode("\n", $lines);
    }

    private function generateSerializer(DtoDefinition $dto): string
    {
        $method = $this->serializerMethods[$dto->class];
        $lines = [];
        $lines[] = '    private function ' . $method . '(mixed $value): array';
        $lines[] = '    {';
        $lines[] = '        if (is_array($value)) {';
        $lines[] = '            return [';
        foreach ($dto->properties as $property) {
            $lines[] = '                ' . var_export($property->name, true) . ' => $value[' . var_export($property->name, true) . '] ?? null,';
        }
        $lines[] = '            ];';
        $lines[] = '        }';
        $lines[] = '        if ($value instanceof \\' . $dto->class . ') {';
        $lines[] = '            return [';
        foreach ($dto->properties as $property) {
            $lines[] = '                ' . var_export($property->name, true) . ' => $value->' . $property->name . ',';
        }
        $lines[] = '            ];';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        throw new \\Stride\\Http\\HttpException(500, \'Invalid response shape.\', \'invalid_response_shape\');';
        $lines[] = '    }';

        return implode("\n", $lines);
    }

    private function generateValidator(DtoDefinition $dto, string $namespace): string
    {
        $class = $this->validatorClasses[$dto->class];
        $lines = [];
        $lines[] = 'final class ' . $class;
        $lines[] = '{';
        $lines[] = '    public function validate(mixed $__strideData, bool $__strideCoerce = false, string $__strideRoot = \'body\'): \\' . $dto->class;
        $lines[] = '    {';
        $lines[] = '        if (!is_array($__strideData)) {';
        $lines[] = '            throw new \\Stride\\Validation\\ValidationException([$__strideRoot => [\'object\']]);';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        $__strideErrors = [];';
        foreach ($dto->properties as $property) {
            $lines[] = '';
            foreach (explode("\n", $this->validatorPropertyCode($property)) as $line) {
                $lines[] = '        ' . $line;
            }
        }
        $lines[] = '';
        $lines[] = '        if ($__strideErrors !== []) {';
        $lines[] = '            throw new \\Stride\\Validation\\ValidationException($__strideErrors);';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return new \\' . $dto->class . '(';
        foreach ($dto->properties as $property) {
            $lines[] = '            ' . $property->name . ': $__stride_' . $property->name . ',';
        }
        $lines[] = '        );';
        $lines[] = '    }';
        $lines[] = '}';

        return implode("\n", $lines);
    }

    private function validatorPropertyCode(DtoProperty $property): string
    {
        $var = '$__stride_' . $property->name;
        $key = var_export($property->name, true);
        $lines = [];
        $lines[] = $var . ' = $__strideData[' . $key . '] ?? null;';
        $lines[] = 'if (' . $var . ' === null) {';
        if ($property->hasDefault) {
            $lines[] = '    ' . $var . ' = ' . $this->literal($property->default) . ';';
        } elseif ($property->nullable) {
            $lines[] = '    // nullable';
        } else {
            $lines[] = '    $__strideErrors[' . $key . '][] = \'required\';';
        }
        $lines[] = '}';
        $lines[] = 'if (' . $var . ' !== null) {';

        if ($property->enumClass !== null) {
            $lines[] = '    if (is_string(' . $var . ') || is_int(' . $var . ')) {';
            $lines[] = '        ' . $var . ' = \\Stride\\Validation\\Enums::from(' . $var . ', \\' . $property->enumClass . '::class);';
            $lines[] = '    }';
            $lines[] = '    if (!' . $var . ' instanceof \\' . $property->enumClass . ') {';
            $lines[] = '        $__strideErrors[' . $key . '][] = \'enum\';';
            $lines[] = '    } else {';
            $this->ruleLines($property, $var, $key, $lines, '        ');
            $lines[] = '    }';
        } else {
            if ($property->type === 'int') {
                $lines[] = '    if ($__strideCoerce && is_string(' . $var . ')) {';
                $lines[] = '        ' . $var . ' = \\Stride\\Validation\\Ints::parse(' . $var . ') ?? ' . $var . ';';
                $lines[] = '    }';
            } elseif ($property->type === 'float') {
                $lines[] = '    if ($__strideCoerce && is_string(' . $var . ') && is_numeric(' . $var . ') && is_finite((float) ' . $var . ')) {';
                $lines[] = '        ' . $var . ' = (float) ' . $var . ';';
                $lines[] = '    }';
            } elseif ($property->type === 'bool') {
                $lines[] = '    if ($__strideCoerce && is_string(' . $var . ')) {';
                $lines[] = '        ' . $var . ' = match (strtolower(' . $var . ')) {';
                $lines[] = '            \'1\', \'true\', \'on\', \'yes\' => true,';
                $lines[] = '            \'0\', \'false\', \'off\', \'no\' => false,';
                $lines[] = '            default => ' . $var . ',';
                $lines[] = '        };';
                $lines[] = '    }';
            }

            $check = match ($property->type) {
                'string' => '!is_string(' . $var . ')',
                'int' => '!is_int(' . $var . ')',
                'float' => '!is_float(' . $var . ')',
                'bool' => '!is_bool(' . $var . ')',
                'array' => '!is_array(' . $var . ')',
                default => 'true',
            };
            $lines[] = '    if (' . $check . ') {';
            $lines[] = '        $__strideErrors[' . $key . '][] = \'' . $property->type . '\';';
            $lines[] = '    } else {';
            $this->ruleLines($property, $var, $key, $lines, '        ');
            $lines[] = '    }';
        }

        $lines[] = '}';

        return implode("\n", $lines);
    }

    /** @param list<string> $lines */
    private function ruleLines(DtoProperty $property, string $var, string $key, array &$lines, string $indent): void
    {
        foreach ($property->rules as $rule) {
            $ruleName = $rule['rule'];
            $arg = $rule['arg'];
            $code = match ($ruleName) {
                'min' => $var . ' < ' . $this->literal($arg),
                'max' => $var . ' > ' . $this->literal($arg),
                'minLength' => '\\Stride\\Validation\\Str::length(' . $var . ') < ' . (int) $arg,
                'maxLength' => '\\Stride\\Validation\\Str::length(' . $var . ') > ' . (int) $arg,
                'email' => 'filter_var(' . $var . ', FILTER_VALIDATE_EMAIL) === false',
                'regex' => 'preg_match(' . var_export($arg, true) . ', ' . $var . ') !== 1',
                'in' => '!in_array(' . ($property->enumClass !== null ? $var . '->value' : $var) . ', ' . $this->export($arg) . ', true)',
                default => 'false',
            };
            $lines[] = $indent . 'if (' . $code . ') {';
            $lines[] = $indent . '    $__strideErrors[' . $key . '][] = ' . var_export($ruleName . ($ruleName === 'min' || $ruleName === 'max' || $ruleName === 'minLength' || $ruleName === 'maxLength' ? ':' . $arg : ''), true) . ';';
            $lines[] = $indent . '}';
        }
    }

    /** @return array<string, array<string, int>> */
    private function buildStaticMap(): array
    {
        $static = [];
        foreach ($this->graph->routes as $route) {
            if ($route->params === []) {
                $static[$route->method][$route->path] = $route->id;
            }
        }

        return $static;
    }

    /** @return array<string, array<string, mixed>> */
    private function buildTree(): array
    {
        $tree = [];
        foreach ($this->graph->routes as $route) {
            $segments = $route->path === '/' ? [] : explode('/', substr($route->path, 1));
            $node = &$tree[$route->method];
            if ($node === null) {
                $node = [];
            }
            $paramIndex = 0;
            $count = count($segments);
            foreach ($segments as $index => $segment) {
                if (str_starts_with($segment, '{')) {
                    $param = $route->params[$paramIndex] ?? null;
                    $paramIndex++;
                    if ($param !== null && $param->optional && $index === $count - 1) {
                        $node[self::ROUTE_KEY] = $route->id;
                    }
                    if (!isset($node[self::PARAM_KEY])) {
                        $node[self::PARAM_KEY] = [];
                    }
                    $node = &$node[self::PARAM_KEY];
                    // a param node can also be a prefix of longer routes; only the route that ends here owns it
                    if ($index === $count - 1) {
                        $node[self::ROUTE_KEY] = $route->id;
                    }
                    continue;
                }

                if (!isset($node[$segment])) {
                    $node[$segment] = [];
                }
                $node = &$node[$segment];
                if ($index === $count - 1) {
                    $node[self::ROUTE_KEY] = $route->id;
                }
            }
            unset($node);
            $node = null;
        }

        return $tree;
    }

    /** @return array<int, array<string, mixed>> */
    private function buildRouteTable(): array
    {
        $table = [];
        foreach ($this->graph->routes as $route) {
            $table[$route->id] = [
                'method' => $route->method,
                'path' => $route->path,
                'params' => $this->paramSpecs($route),
                'name' => $route->name,
            ];
        }

        return $table;
    }

    /** @return array<string, array<string, mixed>> */
    private function paramSpecs(RouteDefinition $route): array
    {
        $params = [];
        foreach ($route->params as $param) {
            $spec = [
                'type' => $param->type,
                'optional' => $param->optional,
                'hasDefault' => $param->hasDefault,
                'default' => $param->default,
            ];
            if ($param->min !== null) {
                $spec['min'] = $param->min;
            }
            if ($param->max !== null) {
                $spec['max'] = $param->max;
            }
            $params[$param->name] = $spec;
        }

        return $params;
    }

    /** @return array<string, array{path: string, params: array<string, array{optional: bool, default?: mixed}>}> */
    private function buildUrlTable(): array
    {
        $urls = [];
        foreach ($this->graph->urls as $url) {
            $urls[$url->name] = ['path' => $url->path, 'params' => $url->params];
        }

        return $urls;
    }

    public function generateRoutesJson(): string
    {
        $routes = [];
        foreach ($this->graph->routes as $route) {
            $routes[] = [
                'id' => $route->id,
                'method' => $route->method,
                'path' => $route->path,
                'params' => $this->paramSpecs($route),
                'name' => $route->name,
                'handler' => $route->controller . '::' . $route->handler,
                'source' => $route->file === null ? null : $route->file . ':' . $route->line,
            ];
        }

        return json_encode(['schema' => 2, 'routes' => $routes], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    private function generateManifest(string $namespace, string $appClass): string
    {
        $boot = [];
        foreach ($this->graph->services as $service) {
            $dependencies = [];
            foreach ($service->dependencies as $dependency) {
                $dependencies[] = $dependency->type;
            }
            $boot[] = [
                'class' => $service->class,
                'kind' => $service->kind,
                'scope' => $service->scope,
                'lazy' => $service->lazy,
                'dependencies' => $dependencies,
            ];
        }
        usort($boot, static fn (array $a, array $b): int => $a['class'] <=> $b['class']);

        $files = [];
        foreach ($this->graph->discovered as $class) {
            $files[$class->file] = true;
        }
        $hashes = [];
        ksort($files);
        foreach (array_keys($files) as $file) {
            $contents = @file_get_contents($file);
            if ($contents !== false) {
                $hashes[] = sha1($contents);
            }
        }

        $manifest = [
            'framework' => Version::VERSION,
            'php' => '^8.3',
            'app_module' => $this->graph->appModule,
            'app_class' => $appClass,
            'app_file' => 'app.php',
            'namespace' => $namespace,
            'engine' => $this->graph->engine,
            'source_hash' => sha1(implode('', $hashes)),
            'boot' => $boot,
        ];

        return "<?php\n\ndeclare(strict_types=1);\n\n// generated by stride build; edit the source, not this file\n\nreturn " . $this->export($manifest) . ";\n";
    }

    private function literal(mixed $value): string
    {
        if ($value instanceof UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }
        if (is_array($value)) {
            return $this->export($value);
        }

        return var_export($value, true);
    }

    private function export(mixed $value): string
    {
        if ($value instanceof UnitEnum) {
            return '\\' . $value::class . '::' . $value->name;
        }
        if (!is_array($value)) {
            return var_export($value, true);
        }

        if ($value === []) {
            return '[]';
        }

        $list = array_is_list($value);
        $items = [];
        foreach ($value as $key => $item) {
            $items[] = ($list ? '' : var_export($key, true) . ' => ') . $this->export($item);
        }

        return '[' . implode(', ', $items) . ']';
    }
}
