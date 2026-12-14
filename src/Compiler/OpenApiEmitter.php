<?php

declare(strict_types=1);

namespace Stride\Compiler;

/**
 * Emits a deterministic OpenAPI 3.1 document from the compiled graph: paths
 * sorted, operations in a fixed method order, schemas sorted by name, and
 * DTO properties in declaration order. Only what the compiler proved is
 * emitted; unprovable shapes stay schema-less instead of guessed.
 */
final class OpenApiEmitter
{
    /** @var array<string, string> DTO class => schema name */
    private array $schemaNames = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly Graph $graph,
        private readonly array $config,
    ) {}

    public function toJson(): string
    {
        return json_encode(
            $this->emit(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /** @return array<string, mixed> */
    public function emit(): array
    {
        $this->assignSchemaNames();

        $document = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $this->stringConfig(['openapi', 'title']) ?? $this->stringConfig(['name']) ?? 'Stride API',
                'version' => $this->stringConfig(['openapi', 'version']) ?? $this->stringConfig(['version']) ?? '1.0.0',
            ],
            'paths' => $this->paths(),
            'components' => [
                'schemas' => $this->schemas(),
            ],
        ];

        $servers = $this->config['openapi']['servers'] ?? null;
        if (is_array($servers) && $servers !== []) {
            $document['servers'] = array_values(array_map(
                static fn (mixed $server): array => ['url' => is_array($server) ? (string) ($server['url'] ?? '/') : (string) $server],
                $servers,
            ));
        }

        return $document;
    }

    /** @return list<string> */
    private function methodOrder(): array
    {
        return ['get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace'];
    }

    /** @return array<string, array<string, mixed>> */
    private function paths(): array
    {
        $byPath = [];
        foreach ($this->graph->routes as $route) {
            $byPath[$this->openApiPath($route->path)][strtolower($route->method)] = $this->operation($route);
        }
        ksort($byPath);

        $order = $this->methodOrder();
        $paths = [];
        foreach ($byPath as $path => $operations) {
            $sorted = [];
            foreach ($order as $method) {
                if (isset($operations[$method])) {
                    $sorted[$method] = $operations[$method];
                }
            }
            foreach ($operations as $method => $operation) {
                $sorted[$method] ??= $operation;
            }
            $paths[$path] = $sorted;
        }

        return $paths;
    }

    /**
     * @param RouteDefinition $route
     * @return array<string, mixed>
     */
    private function operation(RouteDefinition $route): array
    {
        $operation = [
            'operationId' => $route->name ?? $this->operationId($route),
            'responses' => $this->responses($route),
        ];

        $parameters = $this->parameters($route);
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        $requestBody = $this->requestBody($route);
        if ($requestBody !== null) {
            $operation['requestBody'] = $requestBody;
        }

        if ($route->deprecated !== null) {
            $operation['deprecated'] = true;
        }

        return $operation;
    }

    private function operationId(RouteDefinition $route): string
    {
        $short = TypeName::short($route->controller);

        return lcfirst($short) . ucfirst(strtolower($route->method)) . ucfirst($route->handler);
    }

    private function openApiPath(string $path): string
    {
        return (string) preg_replace_callback(
            '/\{([^}]+)\}/',
            static function (array $match): string {
                preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', $match[1], $name);

                return '{' . ($name[0] ?? $match[1]) . '}';
            },
            $path,
        );
    }

    /** @return list<array<string, mixed>> */
    private function parameters(RouteDefinition $route): array
    {
        $parameters = [];
        foreach ($route->params as $param) {
            $binding = $this->bindingFor($route, 'route', $param->name);
            $schema = $this->schemaForType($param->type, $binding?->enum, false, $param->hasDefault, $param->default);
            if ($param->min !== null) {
                $schema['minimum'] = $param->min;
            }
            if ($param->max !== null) {
                $schema['maximum'] = $param->max;
            }
            $parameters[] = ['name' => $param->name, 'in' => 'path', 'required' => true, 'schema' => $schema];
        }

        foreach ($route->bindings as $binding) {
            if ($binding->kind === 'query' || $binding->kind === 'header') {
                $name = $binding->name ?? $binding->parameter;
                $parameters[] = [
                    'name' => $name,
                    'in' => $binding->kind,
                    'required' => !$binding->hasDefault && !$binding->nullable,
                    'schema' => $this->schemaForType($binding->type, $binding->enum, $binding->nullable, $binding->hasDefault, $binding->default),
                ];
            } elseif ($binding->kind === 'query_dto' && $binding->dto !== null && isset($this->graph->dtos[$binding->dto])) {
                foreach ($this->graph->dtos[$binding->dto]->properties as $property) {
                    $parameters[] = [
                        'name' => $property->name,
                        'in' => 'query',
                        'required' => !$property->nullable && !$property->hasDefault,
                        'schema' => $this->propertySchema($property),
                    ];
                }
            }
        }

        return $parameters;
    }

    private function bindingFor(RouteDefinition $route, string $kind, string $name): ?HandlerBinding
    {
        foreach ($route->bindings as $binding) {
            if ($binding->kind === $kind && ($binding->name === $name || $binding->parameter === $name)) {
                return $binding;
            }
        }

        return null;
    }

    /** @return array<string, mixed>|null */
    private function requestBody(RouteDefinition $route): ?array
    {
        if (!in_array(strtoupper($route->method), ['POST', 'PUT', 'PATCH'], true)) {
            return null;
        }

        foreach ($route->bindings as $binding) {
            if ($binding->kind !== 'body' || $binding->dto === null) {
                continue;
            }

            $schema = $this->dtoRef($binding->dto);
            if ($binding->name !== null) {
                $schema = [
                    'type' => 'object',
                    'required' => [$binding->name],
                    'properties' => [$binding->name => $schema],
                ];
            }

            return [
                'required' => !$binding->nullable && !$binding->hasDefault,
                'content' => ['application/json' => ['schema' => $schema]],
            ];
        }

        return null;
    }

    /** @return array<int|string, mixed> */
    private function responses(RouteDefinition $route): array
    {
        $contract = $route->response;
        $status = $contract !== null ? $contract->status : $this->defaultStatus($route);

        $response = ['description' => $this->reason($status)];
        $returnType = $route->returnType === null ? null : ltrim($route->returnType, '?');
        $isResponse = $returnType !== null && is_a($returnType, \Stride\Http\Response::class, true);

        if ($contract !== null && $contract->shape !== null) {
            $response['content'] = [
                $contract->contentType ?? 'application/json' => ['schema' => $this->dtoRef($contract->shape)],
            ];
        } elseif ($contract !== null && $contract->contentType !== null) {
            $schema = str_starts_with($contract->contentType, 'text/') ? ['type' => 'string'] : [];
            $response['content'] = [$contract->contentType => ['schema' => $schema]];
        } elseif ($contract === null && !$isResponse && $returnType !== null && $returnType !== '') {
            if ($returnType === 'string') {
                $response['description'] = $this->reason(200);
                $response['content'] = ['text/plain' => ['schema' => ['type' => 'string']]];
            } elseif ($returnType === 'array') {
                $response['content'] = ['application/json' => ['schema' => ['type' => 'object']]];
            } elseif (isset($this->graph->dtos[$returnType])) {
                $response['content'] = ['application/json' => ['schema' => $this->dtoRef($returnType)]];
            }
        }

        $responses = [(string) $status => $response];

        foreach ($route->throws as $mapping) {
            $key = (string) $mapping->status;
            $error = [
                'description' => $mapping->message ?? $this->reason($mapping->status),
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]],
            ];
            if (isset($responses[$key])) {
                $responses[$key]['content'] ??= $error['content'];
                continue;
            }
            $responses[$key] = $error;
        }

        ksort($responses, SORT_STRING);

        return $responses;
    }

    private function defaultStatus(RouteDefinition $route): int
    {
        $returnType = $route->returnType === null ? '' : ltrim($route->returnType, '?');
        if ($returnType === 'null' || $returnType === 'void') {
            return 204;
        }

        return 200;
    }

    private function reason(int $status): string
    {
        return match ($status) {
            200 => 'OK',
            201 => 'Created',
            204 => 'No Content',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            413 => 'Payload Too Large',
            422 => 'Unprocessable Content',
            500 => 'Internal Server Error',
            default => 'Response',
        };
    }

    private function assignSchemaNames(): void
    {
        $this->schemaNames = [];
        $classes = [];
        $queue = [];
        foreach ($this->graph->routes as $route) {
            foreach ($route->bindings as $binding) {
                if ($binding->dto !== null) {
                    $queue[] = $binding->dto;
                }
            }
            if ($route->response?->shape !== null) {
                $queue[] = $route->response->shape;
            }
        }

        while ($queue !== []) {
            $class = ltrim((string) array_shift($queue), '\\');
            if (isset($classes[$class]) || !isset($this->graph->dtos[$class])) {
                continue;
            }
            $classes[$class] = true;
            foreach ($this->graph->dtos[$class]->properties as $property) {
                $type = ltrim($property->type, '?\\');
                if (isset($this->graph->dtos[$type])) {
                    $queue[] = $type;
                }
            }
        }

        $sorted = array_keys($classes);
        sort($sorted, SORT_STRING);
        $used = [];
        foreach ($sorted as $class) {
            $base = TypeName::short($class);
            $name = $base;
            $suffix = 2;
            while (isset($used[$name])) {
                $name = $base . $suffix;
                $suffix++;
            }
            $used[$name] = true;
            $this->schemaNames[$class] = $name;
        }
    }

    /** @return array<string, mixed> */
    private function schemas(): array
    {
        $schemas = [
            'Error' => [
                'type' => 'object',
                'required' => ['error'],
                'properties' => [
                    'error' => [
                        'type' => 'object',
                        'required' => ['code', 'message'],
                        'properties' => [
                            'code' => ['type' => 'string'],
                            'message' => ['type' => 'string'],
                            'details' => [
                                'type' => 'object',
                                'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        foreach ($this->schemaNames as $class => $name) {
            $dto = $this->graph->dtos[$class];
            $properties = [];
            $required = [];
            foreach ($dto->properties as $property) {
                $properties[$property->name] = $this->propertySchema($property);
                if (!$property->nullable && !$property->hasDefault) {
                    $required[] = $property->name;
                }
            }
            $schema = ['type' => 'object', 'properties' => $properties];
            if ($required !== []) {
                $schema['required'] = $required;
            }
            $schemas[$name] = $schema;
        }

        ksort($schemas, SORT_STRING);

        return $schemas;
    }

    /** @return array<string, mixed> */
    private function dtoRef(string $class): array
    {
        $name = $this->schemaNames[ltrim($class, '\\')] ?? TypeName::short($class);

        return ['$ref' => '#/components/schemas/' . $name];
    }

    /** @return array<string, mixed> */
    private function propertySchema(DtoProperty $property): array
    {
        return $this->schemaForType($property->type, $property->enumClass, $property->nullable, $property->hasDefault, $property->default, $property->rules);
    }

    /**
     * @param list<array{rule: string, arg: mixed}> $rules
     * @return array<string, mixed>
     */
    private function schemaForType(string $type, ?string $enum, bool $nullable, bool $hasDefault, mixed $default, array $rules = []): array
    {
        $type = ltrim($type, '?');

        if ($enum !== null) {
            $values = $this->enumValues($enum);
            if ($values !== []) {
                $base = is_int($values[0]) ? 'integer' : 'string';
                $schema = [
                    'type' => $nullable ? [$base, 'null'] : $base,
                    'enum' => $nullable ? [...$values, null] : $values,
                ];

                return $this->withDefault($schema, $hasDefault, $default);
            }
        }

        $dtoClass = ltrim($type, '\\');
        if (isset($this->graph->dtos[$dtoClass]) && isset($this->schemaNames[$dtoClass])) {
            $ref = $this->dtoRef($dtoClass);
            $schema = $nullable ? ['anyOf' => [$ref, ['type' => 'null']]] : $ref;

            return $this->withDefault($schema, $hasDefault, $default);
        }

        $schema = match ($type) {
            'int', 'integer' => ['type' => 'integer'],
            'float', 'double', 'number' => ['type' => 'number'],
            'bool', 'boolean' => ['type' => 'boolean'],
            'string' => ['type' => 'string'],
            'array' => ['type' => 'array', 'items' => []],
            default => [],
        };

        foreach ($rules as $rule) {
            $arg = $rule['arg'];
            switch ($rule['rule']) {
                case 'email':
                    if (($schema['type'] ?? null) === 'string') {
                        $schema['format'] = 'email';
                    }
                    break;
                case 'minLength':
                    if (is_int($arg)) {
                        $schema['minLength'] = $arg;
                    }
                    break;
                case 'maxLength':
                    if (is_int($arg)) {
                        $schema['maxLength'] = $arg;
                    }
                    break;
                case 'min':
                    if (is_int($arg) || is_float($arg)) {
                        $schema['minimum'] = $arg;
                    }
                    break;
                case 'max':
                    if (is_int($arg) || is_float($arg)) {
                        $schema['maximum'] = $arg;
                    }
                    break;
                case 'regex':
                    if (is_string($arg)) {
                        $schema['pattern'] = $arg;
                    }
                    break;
                case 'in':
                    if (is_array($arg)) {
                        $schema['enum'] = array_values($arg);
                    }
                    break;
            }
        }

        if ($nullable && isset($schema['type']) && is_string($schema['type'])) {
            $schema['type'] = [$schema['type'], 'null'];
        }
        if ($nullable && isset($schema['enum']) && is_array($schema['enum']) && !in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        return $this->withDefault($schema, $hasDefault, $default);
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function withDefault(array $schema, bool $hasDefault, mixed $default): array
    {
        if (!$hasDefault) {
            return $schema;
        }
        if ($default instanceof \BackedEnum) {
            $schema['default'] = $default->value;

            return $schema;
        }
        if ($default === null || is_scalar($default) || is_array($default)) {
            $schema['default'] = $default;
        }

        return $schema;
    }

    /** @return list<int|string> */
    private function enumValues(string $enum): array
    {
        if (!enum_exists($enum)) {
            return [];
        }

        $values = [];
        foreach ($enum::cases() as $case) {
            if ($case instanceof \BackedEnum) {
                $values[] = $case->value;
            }
        }

        return $values;
    }

    /** @param list<string> $path */
    private function stringConfig(array $path): ?string
    {
        $cursor = $this->config;
        foreach ($path as $key) {
            if (!is_array($cursor) || !array_key_exists($key, $cursor)) {
                return null;
            }
            $cursor = $cursor[$key];
        }

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }
}
