<?php

declare(strict_types=1);

namespace Stride\ContractFirst;

use Stride\Cli\CommandProvider;
use Stride\Compiler\Compiler;
use Stride\Compiler\OpenApiEmitter;

final class ContractFirstCommandProvider implements CommandProvider
{
    /** @return list<array{name: string, description: string}> */
    public function commands(): array
    {
        return [
            ['name' => 'contract:generate', 'description' => 'Generate Stride DTO/controller scaffolds from an OpenAPI contract'],
            ['name' => 'contract:verify', 'description' => 'Verify a Stride application against an OpenAPI contract'],
        ];
    }

    public function handle(string $command, string $root, array $config, array $options): int
    {
        $contract = $this->contractPath($root, $options);
        if ($contract === null) {
            fwrite(STDERR, "error: contract document not found\n");

            return 1;
        }

        try {
            $document = (new ContractDocumentLoader())->load($contract);
        } catch (\InvalidArgumentException $exception) {
            fwrite(STDERR, 'error: ' . $exception->getMessage() . "\n");

            return 1;
        }
        $version = $document['openapi'] ?? null;
        if (!is_string($version) || preg_match('/^3\.(?:0|1)\.[0-9]+$/', $version) !== 1) {
            fwrite(STDERR, "error: {$contract} is not an OpenAPI 3 contract\n");

            return 1;
        }

        if ($command === 'contract:generate') {
            return $this->generate($root, $document, $options);
        }

        return $this->verify($root, $config, $document);
    }

    /**
     * @param array<string, mixed> $document
     * @param array<string, mixed> $options
     */
    private function generate(string $root, array $document, array $options): int
    {
        $namespace = $options['namespace'] ?? null;
        if (!is_string($namespace) || $namespace === '') {
            $namespace = 'App\\Contract';
        }
        $namespace = trim($namespace, '\\');
        $out = $options['output'] ?? null;
        if (!is_string($out) || $out === '') {
            $out = 'app/Contract';
        }
        $out = str_starts_with($out, '/') ? rtrim($out, '/') : $root . '/' . rtrim($out, '/');

        try {
            $files = (new ContractGenerator())->generate($document, $namespace);
        } catch (\InvalidArgumentException $exception) {
            fwrite(STDERR, 'error: ' . $exception->getMessage() . "\n");

            return 1;
        }

        $written = 0;
        $kept = 0;
        foreach ($files as $relative => $source) {
            $path = $out . '/' . $relative;
            if (is_file($path)) {
                $kept++;

                continue;
            }
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
                fwrite(STDERR, 'error: cannot create ' . dirname($path) . "\n");

                return 1;
            }
            if (file_put_contents($path, $source) === false) {
                fwrite(STDERR, "error: cannot write {$path}\n");

                return 1;
            }
            $written++;
        }

        echo "generated {$written} contract scaffold files in {$out} ({$kept} already present)\n";

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $contract
     */
    private function verify(string $root, array $config, array $contract): int
    {
        $result = (new Compiler($root, $config))->compile();
        if (!$result->ok()) {
            foreach ($result->diagnostics->all() as $diagnostic) {
                fwrite(STDERR, $diagnostic->format() . "\n");
            }

            return 1;
        }
        $implementation = (new OpenApiEmitter($result->graph, $result->graph->config))->emit();
        $drift = $this->contractDrift(
            $contract,
            is_array($implementation['paths'] ?? null) ? $implementation['paths'] : [],
            $implementation,
        );
        if ($drift === []) {
            echo "contract: routes and operations match\n";

            return 0;
        }
        foreach ($drift as $message) {
            fwrite(STDERR, 'contract drift: ' . $message . "\n");
        }

        return 1;
    }

    /** @var array<string, array<string, mixed>> */
    private array $canonicalCache = [];

    /**
     * @param array<string, mixed> $contract
     * @param array<string, mixed> $implementationPaths
     * @param array<string, mixed> $implementation
     * @return list<string>
     */
    private function contractDrift(array $contract, array $implementationPaths, array $implementation): array
    {
        $this->canonicalCache = [];
        $drift = [];
        $contractPaths = is_array($contract['paths'] ?? null) ? $contract['paths'] : [];
        $contractRoutes = $this->routeOperations($contractPaths, $contract);
        $implementationRoutes = $this->routeOperations($implementationPaths, $implementation);
        foreach (array_diff(array_keys($contractRoutes), array_keys($implementationRoutes)) as $route) {
            $drift[] = "missing implementation route {$route}";
        }
        foreach (array_diff(array_keys($implementationRoutes), array_keys($contractRoutes)) as $route) {
            $drift[] = "implementation route {$route} is absent from contract";
        }

        foreach (array_intersect(array_keys($contractRoutes), array_keys($implementationRoutes)) as $route) {
            $contractOperation = $contractRoutes[$route];
            $implementationOperation = $implementationRoutes[$route];
            foreach ($this->operationDrift(
                $route,
                $contractOperation,
                $implementationOperation,
                $contract,
                $implementation,
            ) as $message) {
                $drift[] = $message;
            }
        }

        return $drift;
    }

    /**
     * @param array<string, mixed> $paths
     * @param array<string, mixed> $document
     * @return array<string, array<string, mixed>>
     */
    private function routeOperations(array $paths, array $document): array
    {
        $routes = [];
        foreach ($paths as $path => $operations) {
            if (!is_string($path) || !is_array($operations)) {
                continue;
            }
            $pathParameters = is_array($operations['parameters'] ?? null) ? $operations['parameters'] : [];
            foreach ($operations as $method => $operation) {
                if (is_string($method) && is_array($operation) && in_array(strtolower($method), ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    $operationParameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];
                    $merged = [];
                    foreach ($pathParameters as $parameter) {
                        $parameter = $this->resolveParameterReference($parameter, $document);
                        if (is_array($parameter) && is_string($parameter['name'] ?? null) && is_string($parameter['in'] ?? null)) {
                            $merged[$parameter['name'] . ':' . $parameter['in']] = $parameter;
                        }
                    }
                    foreach ($operationParameters as $parameter) {
                        $parameter = $this->resolveParameterReference($parameter, $document);
                        if (is_array($parameter) && is_string($parameter['name'] ?? null) && is_string($parameter['in'] ?? null)) {
                            $merged[$parameter['name'] . ':' . $parameter['in']] = $parameter;
                        }
                    }
                    $operation['parameters'] = array_values($merged);
                    $routes[strtolower($method) . ' ' . $this->normalizedPath((string) $path)] = $operation;
                }
            }
        }

        return $routes;
    }

    /** @param array<string, mixed> $contractOperation
     *  @param array<string, mixed> $implementationOperation
     *  @param array<string, mixed> $contract
     *  @param array<string, mixed> $implementation
     *  @return list<string>
     */
    private function operationDrift(
        string $route,
        array $contractOperation,
        array $implementationOperation,
        array $contract,
        array $implementation,
    ): array {
        $drift = [];

        $contractParameters = $this->parameterSignatures($contractOperation, $contract, 'c');
        $implementationParameters = $this->parameterSignatures($implementationOperation, $implementation, 'i');
        foreach (array_diff(array_keys($contractParameters), array_keys($implementationParameters)) as $parameter) {
            $drift[] = "{$route}: missing implementation parameter {$parameter}";
        }
        foreach (array_diff(array_keys($implementationParameters), array_keys($contractParameters)) as $parameter) {
            $drift[] = "{$route}: implementation parameter {$parameter} is absent from contract";
        }
        foreach (array_intersect(array_keys($contractParameters), array_keys($implementationParameters)) as $parameter) {
            if ($contractParameters[$parameter] !== $implementationParameters[$parameter]) {
                $drift[] = "{$route}: parameter {$parameter} differs";
            }
        }

        $contractRequest = $this->requestBodySignature($contractOperation, $contract, 'c');
        $implementationRequest = $this->requestBodySignature($implementationOperation, $implementation, 'i');
        if ($contractRequest !== null && $implementationRequest === null) {
            $drift[] = "{$route}: missing implementation request body";
        } elseif ($contractRequest === null && $implementationRequest !== null) {
            $drift[] = "{$route}: implementation request body is absent from contract";
        } elseif ($contractRequest !== null && $implementationRequest !== null) {
            if ($contractRequest['required'] !== $implementationRequest['required']) {
                $drift[] = "{$route}: request body requiredness differs";
            }
            if ($contractRequest['json'] !== $implementationRequest['json']) {
                $drift[] = "{$route}: request body media type differs";
            } elseif ($contractRequest['json'] && $contractRequest['schema'] !== $implementationRequest['schema']) {
                $drift[] = "{$route}: request body schema differs";
            }
        }

        $contractResponses = is_array($contractOperation['responses'] ?? null) ? $contractOperation['responses'] : [];
        $implementationResponses = is_array($implementationOperation['responses'] ?? null) ? $implementationOperation['responses'] : [];
        foreach ($this->responseDrift(
            $route,
            $contractResponses,
            $implementationResponses,
            $contract,
            $implementation,
        ) as $message) {
            $drift[] = $message;
        }

        return $drift;
    }

    /**
     * @param array<string|int, mixed> $contractResponses
     * @param array<string|int, mixed> $implementationResponses
     * @param array<string, mixed> $contract
     * @param array<string, mixed> $implementation
     * @return list<string>
     */
    private function responseDrift(
        string $route,
        array $contractResponses,
        array $implementationResponses,
        array $contract,
        array $implementation,
    ): array {
        $contractStatuses = [];
        foreach ($contractResponses as $status => $response) {
            $contractStatuses[strtoupper((string) $status)] = $response;
        }
        $implementationStatuses = [];
        foreach ($implementationResponses as $status => $response) {
            $implementationStatuses[strtoupper((string) $status)] = $response;
        }

        $drift = [];
        $claimed = [];
        foreach ($contractStatuses as $status => $response) {
            $status = (string) $status;
            if (!$this->isExactStatus($status)) {
                continue;
            }
            if (!array_key_exists($status, $implementationStatuses)) {
                $drift[] = "{$route}: missing implementation response status {$status}";
                continue;
            }
            $claimed[$status] = true;
            foreach ($this->responseSchemaDrift(
                $route,
                $status,
                $response,
                $implementationStatuses[$status],
                $contract,
                $implementation,
                $status,
            ) as $message) {
                $drift[] = $message;
            }
        }

        foreach ($contractStatuses as $status => $response) {
            $status = (string) $status;
            if ($this->isExactStatus($status)) {
                continue;
            }
            $matched = [];
            if (preg_match('/^([1-5])XX$/', $status) === 1) {
                $prefix = $status[0];
                $inRange = [];
                foreach (array_keys($implementationStatuses) as $implementationStatus) {
                    $implementationStatus = (string) $implementationStatus;
                    if ($this->isExactStatus($implementationStatus) && $implementationStatus[0] === $prefix) {
                        $inRange[] = $implementationStatus;
                    }
                }
                if ($inRange === []) {
                    $drift[] = "{$route}: missing implementation response status {$status}";
                    continue;
                }
                foreach ($inRange as $implementationStatus) {
                    if (!isset($claimed[$implementationStatus])) {
                        $matched[] = $implementationStatus;
                    }
                }
            } elseif ($status === 'DEFAULT') {
                foreach (array_keys($implementationStatuses) as $implementationStatus) {
                    $implementationStatus = (string) $implementationStatus;
                    if (!isset($claimed[$implementationStatus])) {
                        $matched[] = $implementationStatus;
                    }
                }
            } elseif (array_key_exists($status, $implementationStatuses) && !isset($claimed[$status])) {
                $matched[] = $status;
            }
            if ($matched === [] && !array_key_exists($status, $implementationStatuses)
                && preg_match('/^[1-5]XX$/', $status) !== 1 && $status !== 'DEFAULT') {
                $drift[] = "{$route}: missing implementation response status {$status}";
                continue;
            }
            foreach ($matched as $implementationStatus) {
                $claimed[$implementationStatus] = true;
                $label = $implementationStatus === $status ? $status : "{$status} ({$implementationStatus})";
                foreach ($this->responseSchemaDrift(
                    $route,
                    $label,
                    $response,
                    $implementationStatuses[$implementationStatus],
                    $contract,
                    $implementation,
                    $implementationStatus,
                ) as $message) {
                    $drift[] = $message;
                }
            }
        }

        foreach (array_keys($implementationStatuses) as $implementationStatus) {
            $implementationStatus = (string) $implementationStatus;
            if (!isset($claimed[$implementationStatus])) {
                $drift[] = "{$route}: implementation response status {$implementationStatus} is absent from contract";
            }
        }

        return $drift;
    }

    /**
     * @param array<string, mixed> $contract
     * @param array<string, mixed> $implementation
     * @return list<string>
     */
    private function responseSchemaDrift(
        string $route,
        string $label,
        mixed $contractResponse,
        mixed $implementationResponse,
        array $contract,
        array $implementation,
        string $implementationStatus,
    ): array {
        $contractResponse = $this->resolveResponseReference($contractResponse, $contract);
        $implementationResponse = $this->resolveResponseReference($implementationResponse, $implementation);
        if (!is_array($contractResponse) || !is_array($implementationResponse)) {
            return [];
        }
        if ($this->isExactStatus($implementationStatus)
            && in_array((int) $implementationStatus, [204, 205, 304], true)) {
            return [];
        }
        $contractResponseSchema = $this->responseSchema($contractResponse, $contract, 'c');
        $implementationResponseSchema = $this->responseSchema($implementationResponse, $implementation, 'i');
        if ($contractResponseSchema !== null && $implementationResponseSchema === null) {
            return ["{$route}: missing implementation response {$label} schema"];
        }
        if ($contractResponseSchema === null && $implementationResponseSchema !== null) {
            return ["{$route}: implementation response {$label} schema is absent from contract"];
        }
        if ($contractResponseSchema !== null && $implementationResponseSchema !== null
            && $contractResponseSchema !== $implementationResponseSchema) {
            return ["{$route}: response {$label} schema differs"];
        }

        return [];
    }

    private function isExactStatus(string $status): bool
    {
        return preg_match('/^[1-5][0-9]{2}$/', $status) === 1;
    }

    /**
     * @param array<string, mixed> $document
     */
    private function resolveResponseReference(mixed $response, array $document): mixed
    {
        $seen = [];
        while (is_array($response) && is_string($response['$ref'] ?? null)) {
            $ref = $response['$ref'];
            if (!str_starts_with($ref, '#/components/responses/') || isset($seen[$ref])) {
                return $response;
            }
            $seen[$ref] = true;
            $name = substr($ref, strlen('#/components/responses/'));
            $target = $document['components']['responses'][$name] ?? null;
            if (!is_array($target)) {
                return $response;
            }
            $response = $target;
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $document
     * @return array<string, string|false>
     */
    private function parameterSignatures(array $operation, array $document, string $cacheScope = ''): array
    {
        $parameters = [];
        foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
            $parameter = $this->resolveParameterReference($parameter, $document);
            if (!is_array($parameter) || !is_string($parameter['name'] ?? null) || !is_string($parameter['in'] ?? null)) {
                continue;
            }
            $name = $parameter['name'] . ':' . $parameter['in'];
            $schema = is_array($parameter['schema'] ?? null) ? $this->canonicalSchema($parameter['schema'], $document, [], $cacheScope) : 'missing';
            $parameters[$name] = json_encode([
                'required' => (bool) ($parameter['required'] ?? false),
                'schema' => $schema,
            ], JSON_UNESCAPED_SLASHES);
        }

        return $parameters;
    }

    /**
     * @param array<string, mixed> $document
     */
    private function resolveParameterReference(mixed $parameter, array $document): mixed
    {
        $seen = [];
        while (is_array($parameter) && is_string($parameter['$ref'] ?? null)) {
            $ref = $parameter['$ref'];
            if (!str_starts_with($ref, '#/components/parameters/') || isset($seen[$ref])) {
                return $parameter;
            }
            $seen[$ref] = true;
            $name = substr($ref, strlen('#/components/parameters/'));
            $target = $document['components']['parameters'][$name] ?? null;
            if (!is_array($target)) {
                return $parameter;
            }
            $parameter = $target;
        }

        return $parameter;
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $document
     * @return array{required: bool, json: bool, schema: array<string, mixed>|null}|null
     */
    private function requestBodySignature(array $operation, array $document, string $cacheScope = ''): ?array
    {
        $requestBody = $operation['requestBody'] ?? null;
        if (!is_array($requestBody)) {
            return null;
        }
        $seen = [];
        while (is_string($requestBody['$ref'] ?? null)) {
            $ref = $requestBody['$ref'];
            if (!str_starts_with($ref, '#/components/requestBodies/') || isset($seen[$ref])) {
                return null;
            }
            $seen[$ref] = true;
            $name = substr($ref, strlen('#/components/requestBodies/'));
            $target = $document['components']['requestBodies'][$name] ?? null;
            if (!is_array($target)) {
                return null;
            }
            $requestBody = $target;
        }
        $content = $requestBody['content'] ?? null;
        $content = is_array($content) ? $content : [];
        $schema = $this->jsonSchema($content);
        $json = $this->hasJsonContent($content);

        return [
            'required' => (bool) ($requestBody['required'] ?? false),
            'json' => $json,
            'schema' => $schema === null ? null : $this->canonicalSchema($schema, $document, [], $cacheScope),
        ];
    }

    /**
     * @param array<string, mixed> $response
     * @param array<string, mixed> $document
     * @return array<string, mixed>|null
     */
    private function responseSchema(array $response, array $document, string $cacheScope = ''): ?array
    {
        $content = $response['content'] ?? null;
        if (!is_array($content)) {
            return null;
        }
        $schema = $this->jsonSchema($content);

        return $schema === null ? null : $this->canonicalSchema($schema, $document, [], $cacheScope);
    }

    /**
     * @param array<string, mixed> $content
     * @return array<string, mixed>|null
     */
    private function jsonSchema(array $content): ?array
    {
        $selected = null;
        if (array_key_exists('application/json', $content)) {
            $selected = $content['application/json'];
        } else {
            foreach ($content as $mediaType => $media) {
                if (!is_string($mediaType)) {
                    continue;
                }
                $base = strtolower(trim(explode(';', $mediaType, 2)[0]));
                if ($base !== 'application/json' && !str_ends_with($base, '+json')) {
                    continue;
                }
                $selected = $media;
                break;
            }
        }
        if (!is_array($selected) || !is_array($selected['schema'] ?? null)) {
            return null;
        }

        return $selected['schema'];
    }

    /** @param array<string, mixed> $content */
    private function hasJsonContent(array $content): bool
    {
        foreach (array_keys($content) as $mediaType) {
            if (!is_string($mediaType)) {
                continue;
            }
            $base = strtolower(trim(explode(';', $mediaType, 2)[0]));
            if ($base === 'application/json' || str_ends_with($base, '+json')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $schema
     * @param array<string, mixed> $document
     * @param array<string, bool> $seenReferences
     * @return array<string, mixed>
     */
    private function canonicalSchema(array $schema, array $document, array $seenReferences = [], string $cacheScope = ''): array
    {
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
            if (isset($seenReferences[$ref])) {
                return ['$ref' => $ref];
            }
            $name = substr($ref, strlen('#/components/schemas/'));
            $components = is_array($document['components']['schemas'] ?? null) ? $document['components']['schemas'] : [];
            $target = $components[$name] ?? null;
            if (is_array($target)) {
                $nextSeen = $seenReferences;
                $nextSeen[$ref] = true;
                $fullKey = $cacheScope !== '' ? $cacheScope . ':' . $ref : '';
                if ($fullKey !== '' && $seenReferences === [] && isset($this->canonicalCache[$fullKey])) {
                    $resolved = $this->canonicalCache[$fullKey];
                } else {
                    $resolved = $this->canonicalSchema($target, $document, $nextSeen, $cacheScope);
                    if ($fullKey !== '' && $seenReferences === [] && !str_contains(json_encode($resolved) ?: '', '"$ref"')) {
                        $this->canonicalCache[$fullKey] = $resolved;
                    }
                }
                $schema = array_replace($resolved, $schema);
                unset($schema['$ref']);
            }
        }

        if (array_key_exists('nullable', $schema)) {
            $nullable = $schema['nullable'] === true;
            unset($schema['nullable']);
            if ($nullable) {
                $type = $schema['type'] ?? null;
                if (is_string($type)) {
                    $schema['type'] = $type === 'null' ? 'null' : [$type, 'null'];
                } elseif (is_array($type)) {
                    $schema['type'] = [...$type, 'null'];
                }
            }
        }

        unset(
            $schema['description'],
            $schema['title'],
            $schema['example'],
            $schema['examples'],
            $schema['deprecated'],
        );
        ksort($schema);
        foreach ($schema as $key => $value) {
            if (is_array($value) && in_array($key, ['required', 'type'], true)) {
                $schema[$key] = array_values(array_unique($value));
                sort($schema[$key], SORT_REGULAR);
            } elseif (is_array($value) && $key === 'enum') {
                $unique = [];
                foreach ($value as $item) {
                    $itemKey = get_debug_type($item) . ':' . json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $unique[$itemKey] = $item;
                }
                ksort($unique, SORT_STRING);
                $schema[$key] = array_values($unique);
            }
            if (is_array($value) && in_array($key, ['items', 'not', 'additionalProperties'], true)) {
                $schema[$key] = $this->canonicalSchema($value, $document, $seenReferences, $cacheScope);
            } elseif (is_array($value) && in_array($key, ['allOf', 'oneOf', 'anyOf'], true)) {
                $schema[$key] = array_map(fn (mixed $item): mixed => is_array($item) ? $this->canonicalSchema($item, $document, $seenReferences, $cacheScope) : $item, $value);
            } elseif (is_array($value) && in_array($key, ['properties'], true)) {
                $properties = [];
                foreach ($value as $propertyName => $propertySchema) {
                    $properties[$propertyName] = is_array($propertySchema) ? $this->canonicalSchema($propertySchema, $document, $seenReferences, $cacheScope) : $propertySchema;
                }
                ksort($properties);
                $schema[$key] = $properties;
            }
        }

        return $schema;
    }

    private function normalizedPath(string $path): string
    {
        return preg_replace('/\{[^}]+\}/', '{param}', $path) ?? $path;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function contractPath(string $root, array $options): ?string
    {
        $contract = $options['openapi'] ?? null;
        if (!is_string($contract) || $contract === '') {
            $contract = $options['argument'] ?? null;
        }
        if (!is_string($contract) || $contract === '') {
            $contract = 'openapi.json';
        }
        $contract = str_starts_with($contract, '/') ? $contract : $root . '/' . $contract;

        return is_file($contract) ? $contract : null;
    }
}
