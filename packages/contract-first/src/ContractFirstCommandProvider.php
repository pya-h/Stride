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

        $written = 0;
        $kept = 0;
        foreach ((new ContractGenerator())->generate($document, $namespace) as $relative => $source) {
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

    /** @return list<string> */
    private function contractDrift(array $contract, array $implementationPaths, array $implementation): array
    {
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
            $drift = array_merge($drift, $this->operationDrift(
                $route,
                $contractOperation,
                $implementationOperation,
                $contract,
                $implementation,
            ));
        }

        return $drift;
    }

    /** @return array<string, array<string, mixed>> */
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

        $contractParameters = $this->parameterSignatures($contractOperation, $contract);
        $implementationParameters = $this->parameterSignatures($implementationOperation, $implementation);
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

        $contractRequest = $this->requestSchema($contractOperation, $contract);
        $implementationRequest = $this->requestSchema($implementationOperation, $implementation);
        if ($contractRequest !== null && $implementationRequest === null) {
            $drift[] = "{$route}: missing implementation request body";
        } elseif ($contractRequest === null && $implementationRequest !== null) {
            $drift[] = "{$route}: implementation request body is absent from contract";
        } elseif ($contractRequest !== null && $implementationRequest !== null && $contractRequest !== $implementationRequest) {
            $drift[] = "{$route}: request body schema differs";
        }

        $contractResponses = is_array($contractOperation['responses'] ?? null) ? $contractOperation['responses'] : [];
        $implementationResponses = is_array($implementationOperation['responses'] ?? null) ? $implementationOperation['responses'] : [];
        $contractStatusMap = $this->statusMap($contractResponses);
        $implementationStatusMap = $this->statusMap($implementationResponses);
        foreach (array_diff(array_keys($contractStatusMap), array_keys($implementationStatusMap)) as $status) {
            $drift[] = "{$route}: missing implementation response status {$status}";
        }
        foreach (array_diff(array_keys($implementationStatusMap), array_keys($contractStatusMap)) as $status) {
            $drift[] = "{$route}: implementation response status {$status} is absent from contract";
        }
        foreach (array_intersect(array_keys($contractStatusMap), array_keys($implementationStatusMap)) as $status) {
            $contractResponse = $this->resolveResponseReference($contractStatusMap[$status], $contract);
            $implementationStatus = $this->resolveResponseReference($implementationStatusMap[$status], $implementation);
            if (!is_array($contractResponse) || !is_array($implementationStatus)) {
                continue;
            }
            $contractResponseSchema = $this->responseSchema($contractResponse, $contract);
            $implementationResponseSchema = $this->responseSchema($implementationStatus, $implementation);
            if ($contractResponseSchema !== null && $implementationResponseSchema === null) {
                $drift[] = "{$route}: missing implementation response {$status} schema";
            } elseif ($contractResponseSchema === null && $implementationResponseSchema !== null) {
                $drift[] = "{$route}: implementation response {$status} schema is absent from contract";
            } elseif ($contractResponseSchema !== null && $implementationResponseSchema !== null && $contractResponseSchema !== $implementationResponseSchema) {
                $drift[] = "{$route}: response {$status} schema differs";
            }
        }

        return $drift;
    }

    /**
     * @param array<string|int, mixed> $responses
     * @return array<string, mixed>
     */
    private function statusMap(array $responses): array
    {
        $map = [];
        foreach ($responses as $status => $response) {
            $map[(string) $status] = $response;
        }

        return $map;
    }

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

    /** @return array<string, string> */
    private function parameterSignatures(array $operation, array $document): array
    {
        $parameters = [];
        foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
            $parameter = $this->resolveParameterReference($parameter, $document);
            if (!is_array($parameter) || !is_string($parameter['name'] ?? null) || !is_string($parameter['in'] ?? null)) {
                continue;
            }
            $name = $parameter['name'] . ':' . $parameter['in'];
            $schema = is_array($parameter['schema'] ?? null) ? $this->canonicalSchema($parameter['schema'], $document) : 'missing';
            $parameters[$name] = json_encode([
                'required' => (bool) ($parameter['required'] ?? false),
                'schema' => $schema,
            ], JSON_UNESCAPED_SLASHES);
        }

        return $parameters;
    }

    private function resolveParameterReference(mixed $parameter, array $document): mixed
    {
        if (!is_array($parameter) || !is_string($parameter['$ref'] ?? null)) {
            return $parameter;
        }
        $ref = $parameter['$ref'];
        if (!str_starts_with($ref, '#/components/parameters/')) {
            return $parameter;
        }
        $name = substr($ref, strlen('#/components/parameters/'));
        $target = $document['components']['parameters'][$name] ?? null;

        return is_array($target) ? $target : $parameter;
    }

    private function requestSchema(array $operation, array $document): ?array
    {
        $requestBody = $operation['requestBody'] ?? null;
        if (!is_array($requestBody)) {
            return null;
        }
        $seen = [];
        while (is_array($requestBody) && is_string($requestBody['$ref'] ?? null)) {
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
        if (!is_array($content)) {
            return null;
        }
        $media = $content['application/json'] ?? $content['application/*+json'] ?? null;
        if (!is_array($media) || !is_array($media['schema'] ?? null)) {
            return null;
        }

        return $this->canonicalSchema($media['schema'], $document);
    }

    /** @param array<string, mixed> $response */
    private function responseSchema(array $response, array $document): ?array
    {
        $content = $response['content'] ?? null;
        if (!is_array($content)) {
            return null;
        }
        $media = $content['application/json'] ?? $content['application/*+json'] ?? null;
        if (!is_array($media) || !is_array($media['schema'] ?? null)) {
            return null;
        }

        return $this->canonicalSchema($media['schema'], $document);
    }

    /** @return array<string, mixed> */
    private function canonicalSchema(array $schema, array $document, array $seenReferences = []): array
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
                $seenReferences[$ref] = true;
                $schema = array_replace($this->canonicalSchema($target, $document, $seenReferences), $schema);
                unset($schema['$ref']);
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
            if (is_array($value) && in_array($key, ['required', 'enum', 'type'], true)) {
                $schema[$key] = array_values(array_unique($value));
                sort($schema[$key], SORT_REGULAR);
            }
            if (is_array($value) && in_array($key, ['items', 'not', 'additionalProperties'], true)) {
                $schema[$key] = $this->canonicalSchema($value, $document, $seenReferences);
            } elseif (is_array($value) && in_array($key, ['allOf', 'oneOf', 'anyOf'], true)) {
                $schema[$key] = array_map(fn (mixed $item): mixed => is_array($item) ? $this->canonicalSchema($item, $document, $seenReferences) : $item, $value);
            } elseif (is_array($value) && in_array($key, ['properties'], true)) {
                $properties = [];
                foreach ($value as $propertyName => $propertySchema) {
                    $properties[$propertyName] = is_array($propertySchema) ? $this->canonicalSchema($propertySchema, $document, $seenReferences) : $propertySchema;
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
