<?php

declare(strict_types=1);

namespace Stride\HttpClient\Codegen;

use InvalidArgumentException;

final class HttpClientGenerator
{
    private const PHP_RESERVED = [
        'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone',
        'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'enum', 'eval', 'exit',
        'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if',
        'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list',
        'match', 'namespace', 'new', 'or', 'print', 'private', 'protected', 'public', 'readonly', 'require',
        'require_once', 'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use', 'var',
        'while', 'xor', 'yield', 'true', 'false', 'null', 'self', 'parent', 'this',
        'globals', '_server', '_get', '_post', '_files', '_cookie', '_session', '_request', '_env',
    ];

    private const GENERATED_LOCALS = [
        'uri', 'query', 'headers', 'response', 'payload', 'cookies',
        '__queryValue', '__queryValues', '__queryEncoded', '__queryItem',
    ];

    /** @return array<string, string> */
    public function generate(array $document, string $namespace, string $clientName = 'ApiClient'): array
    {
        $namespace = trim($namespace, '\\');
        if ($namespace === '' || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $namespace) !== 1) {
            throw new InvalidArgumentException("invalid PHP namespace: {$namespace}");
        }
        $clientName = $this->className($clientName);

        $schemas = is_array($document['components']['schemas'] ?? null) ? $document['components']['schemas'] : [];
        $namedSchemas = [];
        foreach ($schemas as $name => $schema) {
            $name = (string) $name;
            if (!is_array($schema)) {
                throw new InvalidArgumentException("invalid component schema: {$name}");
            }
            $namedSchemas[$name] = $schema;
            $this->validateSchema($schema, $document, 'schema ' . $name);
        }

        /** @var array<string, string> $classMap schema name => DTO class */
        $classMap = [];
        $usedClasses = [
            strtolower($clientName) => true,
            'httpclientexception' => true,
        ];
        foreach ($namedSchemas as $name => $schema) {
            if (isset($schema['$ref']) || !$this->isDtoSchema($schema)) {
                continue;
            }
            $classMap[$name] = $this->uniqueName($this->className($name), $usedClasses);
        }

        $files = [];
        foreach ($classMap as $name => $class) {
            $files['Dtos/' . $class . '.php'] = $this->dtoSource(
                $namespace,
                $class,
                $namedSchemas[$name],
                $document,
                $classMap,
            );
        }

        $files['HttpClientException.php'] = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class HttpClientException extends \\RuntimeException\n{\n"
            . "    public function __construct(string \$message, public readonly int \$status, public readonly mixed \$responseBody)\n"
            . "    {\n        parent::__construct(\$message);\n    }\n}\n";

        $paths = is_array($document['paths'] ?? null) ? $document['paths'] : [];
        $files[$clientName . '.php'] = $this->clientSource($namespace, $clientName, $paths, $document, $classMap);

        return $files;
    }

    private function dtoSource(string $namespace, string $class, array $schema, array $document, array $classMap): string
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $requiredList = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $required = array_fill_keys(
            array_map('strval', array_filter($requiredList, 'is_string')),
            true,
        );
        $entries = [];
        $usedNames = [];
        foreach ($properties as $name => $property) {
            if (!is_array($property)) {
                continue;
            }
            $name = (string) $name;
            $primaryName = $this->phpIdentifier($name);
            $phpName = $this->uniqueName($primaryName, $usedNames);
            $info = $this->typeInfo($property, $document, $classMap);
            $entries[] = [
                'json' => $name,
                'php' => $phpName,
                'info' => $info,
                'required' => isset($required[$name]),
            ];
        }

        $ordered = [...$entries];
        usort($ordered, static fn (array $a, array $b): int => ($b['required'] <=> $a['required']));
        $params = [];
        foreach ($ordered as $entry) {
            /** @var array{json: string, php: string, info: array<string, mixed>, required: bool} $entry */
            $info = $entry['info'];
            $nullable = !$entry['required'] || (bool) $info['nullable'];
            $type = $this->declarationType($info, $nullable);
            $params[] = '        public ' . $type . ' $' . $entry['php']
                . ($entry['required'] ? '' : ' = null') . ',';
        }

        $assignments = [];
        $array = [];
        foreach ($entries as $entry) {
            /** @var array{json: string, php: string, info: array<string, mixed>, required: bool} $entry */
            $raw = $entry['required']
                ? '$data[' . var_export($entry['json'], true) . ']'
                : '($data[' . var_export($entry['json'], true) . '] ?? null)';
            $nullable = !$entry['required'] || (bool) $entry['info']['nullable'];
            $converted = $this->fromArrayExpression($entry['info'], $raw, $nullable);
            $assignments[] = '            ' . $entry['php'] . ': ' . $converted . ',';
            $array[] = '            ' . var_export($entry['json'], true) . ' => '
                . $this->toArrayExpression($entry['info'], '$this->' . $entry['php'], true) . ',';
        }

        $constructor = $params === [] ? '' : "\n" . implode("\n", $params);
        $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class {$class}\n{\n";
        $source .= "    public function __construct({$constructor}\n    ) {}\n\n";
        $source .= "    /** @param array<string,mixed> \$data */\n";
        $source .= "    public static function fromArray(array \$data): self\n    {\n        return new self(\n";
        $source .= implode("\n", $assignments);
        $source .= "\n        );\n    }\n\n";
        $source .= "    /** @return array<string,mixed> */\n    public function toArray(): array\n    {\n        return [\n";
        $source .= implode("\n", $array);
        $source .= "\n        ];\n    }\n}\n";

        return $source;
    }

    private function clientSource(string $namespace, string $clientName, array $paths, array $document, array $classMap): string
    {
        $methods = [];
        $usedMethods = [];
        foreach ($paths as $path => $operations) {
            $path = (string) $path;
            if (!is_array($operations)) {
                continue;
            }
            $pathParameters = is_array($operations['parameters'] ?? null) ? $operations['parameters'] : [];
            foreach ($operations as $method => $operation) {
                if (!is_string($method) || !is_array($operation)) {
                    continue;
                }
                $method = strtolower($method);
                if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    continue;
                }
                $operationParameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];
                $parameters = $this->mergeParameters($pathParameters, $operationParameters, $document, $method . ' ' . $path);
                $base = $this->operationMethodName($method, $path, $operation);
                if (str_starts_with($base, '__')) {
                    $base = 'operation' . ucfirst($base);
                }
                $name = $this->uniqueName($base, $usedMethods);
                $methods[] = $this->methodSource(
                    $name,
                    $path,
                    $method,
                    $operation,
                    $document,
                    $classMap,
                    $parameters,
                );
            }
        }

        $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n";
        $source .= "final class {$clientName}\n{\n";
        $source .= "    /** @var null|\\Closure(string,string,array<string,string>,mixed):array{status:int,headers:array<string,string>,body:mixed} */\n";
        $source .= "    private ?\\Closure \$transport;\n\n";
        $source .= "    public function __construct(private readonly string \$baseUrl, ?\\Closure \$transport = null)\n";
        $source .= "    {\n        \$this->transport = \$transport;\n    }\n\n";
        $source .= "    /** @param array<string,string> \$headers @return array{status:int,headers:array<string,string>,body:mixed} */\n";
        $source .= "    private function send(string \$method, string \$uri, array \$headers, mixed \$body): array\n";
        $source .= "    {\n";
        $source .= "        if (\$this->transport !== null) {\n";
        $source .= "            return (\$this->transport)(\$method, \$uri, \$headers, \$body);\n";
        $source .= "        }\n";
        $source .= "        \$streamHeaders = [];\n";
        $source .= "        foreach (\$headers as \$name => \$value) {\n";
        $source .= "            if (preg_match('/[\\r\\n]/', \$name . \$value) === 1) {\n";
        $source .= "                throw new \\InvalidArgumentException('Invalid HTTP header: line breaks are not allowed.');\n";
        $source .= "            }\n";
        $source .= "            \$streamHeaders[] = \$name . ': ' . \$value;\n";
        $source .= "        }\n";
        $source .= "        \$context = stream_context_create(['http' => [\n";
        $source .= "            'method' => \$method,\n";
        $source .= "            'header' => implode(\"\\r\\n\", \$streamHeaders),\n";
        $source .= "            'content' => \$body === null ? '' : json_encode(\$body, JSON_THROW_ON_ERROR),\n";
        $source .= "            'ignore_errors' => true,\n";
        $source .= "        ]]);\n";
        $source .= "        \$raw = @file_get_contents(\$uri, false, \$context);\n";
        $source .= "        \$status = 0;\n";
        $source .= "        foreach (\$http_response_header ?? [] as \$header) {\n";
        $source .= "            if (preg_match('/^HTTP\\/\\S+\\s+(\\d+)/', \$header, \$match)) {\n";
        $source .= "                \$status = (int) \$match[1];\n";
        $source .= "            }\n";
        $source .= "        }\n";
        $source .= "        \$decoded = json_decode((string) \$raw, true);\n";
        $source .= "        return ['status' => \$status, 'headers' => [], 'body' => json_last_error() === JSON_ERROR_NONE ? \$decoded : (string) \$raw];\n";
        $source .= "    }\n\n";
        $source .= implode("\n\n", $methods);
        $source .= "\n}\n";

        return $source;
    }

    /**
     * @param list<mixed> $pathParameters
     * @param list<mixed> $operationParameters
     * @return list<array<string, mixed>>
     */
    private function mergeParameters(array $pathParameters, array $operationParameters, array $document, string $context): array
    {
        $merged = [];
        foreach ([...$pathParameters, ...$operationParameters] as $parameter) {
            $parameter = $this->resolveParameter($parameter, $document, $context);
            if ($parameter === null) {
                continue;
            }
            $key = (string) ($parameter['in'] ?? '') . ':' . (string) ($parameter['name'] ?? '');
            $merged[$key] = $parameter;
        }

        return array_values($merged);
    }

    /**
     * @param list<array<string, mixed>> $parameters
     */
    private function methodSource(
        string $methodName,
        string $path,
        string $httpMethod,
        array $operation,
        array $document,
        array $classMap,
        array $parameters,
    ): string {
        $context = $httpMethod . ' ' . $path;
        $body = $this->requestBody($operation, $document, $classMap, $context);
        $usedVariables = array_fill_keys(array_map('strtolower', self::GENERATED_LOCALS), true);
        if ($body !== null) {
            $usedVariables['body'] = true;
        }

        $paramEntries = [];
        foreach ($parameters as $parameter) {
            $parameterName = (string) ($parameter['name'] ?? '');
            if ($parameterName === '') {
                continue;
            }
            $location = (string) ($parameter['in'] ?? '');
            if (!in_array($location, ['path', 'query', 'header', 'cookie'], true)) {
                throw new InvalidArgumentException("unsupported parameter location '{$location}' for {$context}");
            }
            $schema = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : ['type' => 'string'];
            $this->validateSchema($schema, $document, $context . ' parameter ' . $parameterName);
            $info = $this->typeInfo($schema, $document, $classMap);
            if (!in_array($info['kind'], ['scalar', 'array'], true)
                || ($info['kind'] === 'array' && $location !== 'query')
                || ($info['kind'] === 'array' && (!isset($info['item']) || $info['item']['kind'] !== 'scalar'))) {
                throw new InvalidArgumentException("unsupported schema for {$location} parameter {$parameterName} in {$context}");
            }
            $phpName = $this->uniqueName($this->phpIdentifier($parameterName), $usedVariables);
            $required = $location === 'path' || (bool) ($parameter['required'] ?? false);
            if ($location === 'path') {
                $required = true;
            }
            $paramEntries[] = [
                'name' => $parameterName,
                'php' => $phpName,
                'location' => $location,
                'required' => $required,
                'info' => $info,
                'parameter' => $parameter,
            ];
        }

        $requiredArgs = [];
        $optionalArgs = [];
        foreach ($paramEntries as $entry) {
            /** @var array{name: string, php: string, location: string, required: bool, info: array<string, mixed>, parameter: array<string, mixed>} $entry */
            $type = $this->declarationType($entry['info'], !$entry['required'] || (bool) $entry['info']['nullable']);
            $arg = $type . ' $' . $entry['php'];
            if ($entry['required']) {
                $requiredArgs[] = $arg;
            } else {
                $optionalArgs[] = $arg . ' = null';
            }
        }
        if ($body !== null) {
            $bodyNullable = !$body['required'] || (bool) $body['info']['nullable'];
            $bodyType = $this->declarationType($body['info'], $bodyNullable);
            $bodyArg = $bodyType . ' $body';
            if ($body['required']) {
                $requiredArgs[] = $bodyArg;
            } else {
                $optionalArgs[] = $bodyArg . ' = null';
            }
        }

        $pathLiteral = str_starts_with($path, '/') ? $path : '/' . $path;
        $lines = [];
        $lines[] = '        $uri = rtrim($this->baseUrl, \'/\') . ' . var_export($pathLiteral, true) . ';';
        foreach ($paramEntries as $entry) {
            if ($entry['location'] !== 'path') {
                continue;
            }
            $lines[] = '        $uri = str_replace(' . var_export('{' . $entry['name'] . '}', true) . ', rawurlencode('
                . $this->scalarStringExpression('$' . $entry['php']) . '), $uri);';
        }

        $queryEntries = array_values(array_filter($paramEntries, static fn (array $entry): bool => $entry['location'] === 'query'));
        if ($queryEntries !== []) {
            $lines[] = '        $query = [];';
            foreach ($queryEntries as $entry) {
                $lines = array_merge($lines, $this->queryLines($entry));
            }
            $lines[] = '        if ($query !== []) {';
            $lines[] = "            \$uri .= (str_contains(\$uri, '?') ? '&' : '?') . implode('&', \$query);";
            $lines[] = '        }';
        }

        $lines[] = '        $headers = [];';
        if ($body !== null) {
            $lines[] = '        $payload = ' . $this->bodyPayloadExpression($body) . ';';
            $lines[] = '        if ($payload !== null) {';
            $lines[] = "            \$headers['Content-Type'] = 'application/json';";
            $lines[] = '        }';
        }
        foreach ($paramEntries as $entry) {
            if ($entry['location'] !== 'header') {
                continue;
            }
            $assignment = '$headers[' . var_export($entry['name'], true) . '] = '
                . $this->scalarStringExpression('$' . $entry['php']) . ';';
            if ($entry['required'] && !$entry['info']['nullable']) {
                $lines[] = '        ' . $assignment;
            } else {
                $lines[] = '        if ($' . $entry['php'] . ' !== null) {';
                $lines[] = '            ' . $assignment;
                $lines[] = '        }';
            }
        }
        $cookieEntries = array_values(array_filter($paramEntries, static fn (array $entry): bool => $entry['location'] === 'cookie'));
        if ($cookieEntries !== []) {
            $lines[] = '        $cookies = [];';
            foreach ($cookieEntries as $entry) {
                $value = $this->scalarStringExpression('$' . $entry['php']);
                $line = '$cookies[] = ' . var_export(rawurlencode($entry['name']) . '=', true) . ' . rawurlencode(' . $value . ');';
                if ($entry['required'] && !$entry['info']['nullable']) {
                    $lines[] = '        ' . $line;
                } else {
                    $lines[] = '        if ($' . $entry['php'] . ' !== null) {';
                    $lines[] = '            ' . $line;
                    $lines[] = '        }';
                }
            }
            $lines[] = '        if ($cookies !== []) {';
            $lines[] = "            \$headers['Cookie'] = implode('; ', \$cookies);";
            $lines[] = '        }';
        }

        $lines[] = '        $response = $this->send(' . var_export(strtoupper($httpMethod), true) . ', $uri, $headers, '
            . ($body !== null ? '$payload' : 'null') . ');';
        $lines[] = "        if (\$response['status'] < 200 || \$response['status'] >= 300) {";
        $lines[] = "            throw new HttpClientException('HTTP request failed', \$response['status'], \$response['body']);";
        $lines[] = '        }';

        $responseInfo = $this->responseInfo($operation, $document, $classMap, $context);
        $converted = $this->fromArrayExpression($responseInfo, '$response[\'body\']', (bool) $responseInfo['nullable']);
        $lines[] = '        return ' . $converted . ';';

        $signature = implode(', ', [...$requiredArgs, ...$optionalArgs]);
        $source = '    public function ' . $methodName . '(' . $signature . '): '
            . $this->declarationType($responseInfo, (bool) $responseInfo['nullable']) . "\n";
        $source .= "    {\n" . implode("\n", $lines) . "\n    }";

        return $source;
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    private function queryLines(array $entry): array
    {
        $variable = '$' . $entry['php'];
        $name = rawurlencode($entry['name']) . '=';
        $isArray = $entry['info']['kind'] === 'array';
        $guarded = !$entry['required'] || (bool) $entry['info']['nullable'];
        $lines = [];
        $indent = '        ';
        if ($guarded) {
            $lines[] = $indent . 'if (' . $variable . ' !== null) {';
            $indent .= '    ';
        }
        if (!$isArray) {
            $lines[] = $indent . '$query[] = ' . var_export($name, true) . ' . rawurlencode('
                . $this->scalarStringExpression($variable) . ');';
        } else {
            $parameter = $entry['parameter'];
            $style = is_string($parameter['style'] ?? null) ? $parameter['style'] : 'form';
            if (!in_array($style, ['form', 'spaceDelimited', 'pipeDelimited'], true)) {
                throw new InvalidArgumentException("unsupported query parameter style: {$style}");
            }
            $explode = array_key_exists('explode', $parameter) ? (bool) $parameter['explode'] : $style === 'form';
            $delimiter = match ($style) {
                'spaceDelimited' => ' ',
                'pipeDelimited' => '|',
                default => ',',
            };
            $lines[] = $indent . '$__queryValues = [];';
            $lines[] = $indent . 'foreach (' . $variable . ' as $__queryItem) {';
            $lines[] = $indent . '    if ($__queryItem !== null) {';
            $lines[] = $indent . '        $__queryValues[] = ' . $this->scalarStringExpression('$__queryItem') . ';';
            $lines[] = $indent . '    }';
            $lines[] = $indent . '}';
            if ($explode) {
                $lines[] = $indent . 'foreach ($__queryValues as $__queryEncoded) {';
                $lines[] = $indent . '    $query[] = ' . var_export($name, true) . ' . rawurlencode($__queryEncoded);';
                $lines[] = $indent . '}';
            } else {
                $lines[] = $indent . 'if ($__queryValues !== []) {';
                $lines[] = $indent . '    $query[] = ' . var_export($name, true) . ' . rawurlencode(implode('
                    . var_export($delimiter, true) . ', $__queryValues));';
                $lines[] = $indent . '}';
            }
        }
        if ($guarded) {
            $lines[] = '        }';
        }

        return $lines;
    }

    /**
     * @return array{php: string, info: array<string, mixed>, required: bool}|null
     */
    private function requestBody(array $operation, array $document, array $classMap, string $context): ?array
    {
        $requestBody = $operation['requestBody'] ?? null;
        if ($requestBody === null) {
            return null;
        }
        $requestBody = $this->resolveRequestBody($requestBody, $document, $context);
        $schema = $this->jsonSchema(is_array($requestBody['content'] ?? null) ? $requestBody['content'] : []);
        if ($schema === null) {
            throw new InvalidArgumentException("unsupported request body in {$context}: expected application/json content");
        }
        $this->validateSchema($schema, $document, $context . ' request body');
        $info = $this->typeInfo($schema, $document, $classMap);

        return [
            'php' => $info['php'],
            'info' => $info,
            'required' => (bool) ($requestBody['required'] ?? false),
        ];
    }

    /** @param array{php: string, info: array<string, mixed>, required: bool} $body */
    private function bodyPayloadExpression(array $body): string
    {
        $maybeNull = !$body['required'] || (bool) $body['info']['nullable'];
        if ($body['info']['kind'] === 'dto') {
            return $maybeNull ? '($body === null ? null : $body->toArray())' : '$body->toArray()';
        }

        return $this->toArrayExpression($body['info'], '$body', $maybeNull);
    }

    /** @return array<string, mixed> */
    private function responseInfo(array $operation, array $document, array $classMap, string $context): array
    {
        $responses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
        foreach ($responses as $status => $response) {
            $statusText = (string) $status;
            if (!$this->isSuccessfulStatus($statusText)) {
                continue;
            }
            $response = $this->resolveResponse($response, $document, $context);
            if (!is_array($response)) {
                continue;
            }
            $schema = $this->jsonSchema(is_array($response['content'] ?? null) ? $response['content'] : []);
            if ($schema === null) {
                continue;
            }
            $this->validateSchema($schema, $document, $context . ' response ' . $statusText);
            $info = $this->typeInfo($schema, $document, $classMap);

            return [
                'kind' => $info['kind'],
                'php' => $info['php'],
                'nullable' => $info['nullable'],
                ...array_intersect_key($info, ['dto' => true, 'item' => true]),
            ];
        }

        return ['kind' => 'mixed', 'php' => 'mixed', 'nullable' => false];
    }

    private function isSuccessfulStatus(string $status): bool
    {
        return preg_match('/^2(?:[0-9]{2}|xx)$/i', $status) === 1;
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
        if (!is_array($selected)) {
            return null;
        }
        $schema = $selected['schema'] ?? [];

        return is_array($schema) ? $schema : null;
    }

    private function resolveParameter(mixed $parameter, array $document, string $context): ?array
    {
        $seen = [];
        while (is_array($parameter) && is_string($parameter['$ref'] ?? null)) {
            $ref = $parameter['$ref'];
            if (!str_starts_with($ref, '#/components/parameters/')) {
                throw new InvalidArgumentException("unsupported parameter reference {$ref} in {$context}");
            }
            if (isset($seen[$ref])) {
                throw new InvalidArgumentException("cyclic parameter reference {$ref} in {$context}");
            }
            $seen[$ref] = true;
            $name = substr($ref, strlen('#/components/parameters/'));
            $target = $document['components']['parameters'][$name] ?? null;
            if (!is_array($target)) {
                throw new InvalidArgumentException("unknown parameter reference {$ref} in {$context}");
            }
            $parameter = $target;
        }
        if (!is_array($parameter)) {
            return null;
        }
        if (!is_string($parameter['name'] ?? null) || !is_string($parameter['in'] ?? null)) {
            return null;
        }

        return $parameter;
    }

    private function resolveRequestBody(mixed $requestBody, array $document, string $context): array
    {
        $seen = [];
        while (is_array($requestBody) && is_string($requestBody['$ref'] ?? null)) {
            $ref = $requestBody['$ref'];
            if (!str_starts_with($ref, '#/components/requestBodies/')) {
                throw new InvalidArgumentException("unsupported request body reference {$ref} in {$context}");
            }
            if (isset($seen[$ref])) {
                throw new InvalidArgumentException("cyclic request body reference {$ref} in {$context}");
            }
            $seen[$ref] = true;
            $name = substr($ref, strlen('#/components/requestBodies/'));
            $target = $document['components']['requestBodies'][$name] ?? null;
            if (!is_array($target)) {
                throw new InvalidArgumentException("unknown request body reference {$ref} in {$context}");
            }
            $requestBody = $target;
        }
        if (!is_array($requestBody)) {
            throw new InvalidArgumentException("invalid request body in {$context}");
        }

        return $requestBody;
    }

    private function resolveResponse(mixed $response, array $document, string $context): ?array
    {
        $seen = [];
        while (is_array($response) && is_string($response['$ref'] ?? null)) {
            $ref = $response['$ref'];
            if (!str_starts_with($ref, '#/components/responses/')) {
                throw new InvalidArgumentException("unsupported response reference {$ref} in {$context}");
            }
            if (isset($seen[$ref])) {
                throw new InvalidArgumentException("cyclic response reference {$ref} in {$context}");
            }
            $seen[$ref] = true;
            $name = substr($ref, strlen('#/components/responses/'));
            $target = $document['components']['responses'][$name] ?? null;
            if (!is_array($target)) {
                throw new InvalidArgumentException("unknown response reference {$ref} in {$context}");
            }
            $response = $target;
        }

        return is_array($response) ? $response : null;
    }

    private function operationMethodName(string $method, string $path, array $operation): string
    {
        $operationId = $operation['operationId'] ?? null;
        if (!is_string($operationId) || $operationId === '') {
            $operationId = $method . '_' . str_replace(['/', '{', '}'], ['_', '', ''], $path);
        }

        return lcfirst($this->identifier($operationId));
    }

    /**
     * @return array<string, mixed>
     */
    private function typeInfo(array $schema, array $document, array $classMap): array
    {
        $nullable = $this->schemaNullable($schema);
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref)) {
            $name = substr($ref, strlen('#/components/schemas/'));
            [$targetName, $target, $targetNullable] = $this->resolveSchemaReference($name, $document, $classMap);
            if (isset($classMap[$targetName])) {
                return [
                    'kind' => 'dto',
                    'php' => $classMap[$targetName],
                    'dto' => $classMap[$targetName],
                    'nullable' => $nullable || $targetNullable,
                ];
            }
            $info = $this->typeInfo($target, $document, $classMap);
            $info['nullable'] = $nullable || $targetNullable || (bool) $info['nullable'];

            return $info;
        }

        $type = $this->schemaType($schema);
        if ($type === 'integer') {
            return ['kind' => 'scalar', 'php' => 'int', 'nullable' => $nullable];
        }
        if ($type === 'number') {
            return ['kind' => 'scalar', 'php' => 'float', 'nullable' => $nullable];
        }
        if ($type === 'boolean') {
            return ['kind' => 'scalar', 'php' => 'bool', 'nullable' => $nullable];
        }
        if ($type === 'string') {
            return ['kind' => 'scalar', 'php' => 'string', 'nullable' => $nullable];
        }
        if ($type === 'array') {
            $items = $schema['items'] ?? null;
            $itemInfo = is_array($items) ? $this->typeInfo($items, $document, $classMap) : null;

            return [
                'kind' => 'array',
                'php' => 'array',
                'nullable' => $nullable,
                'item' => $itemInfo,
            ];
        }
        if ($type === 'object') {
            return ['kind' => 'object', 'php' => 'array', 'nullable' => $nullable];
        }
        if ($type === 'null') {
            return ['kind' => 'mixed', 'php' => 'mixed', 'nullable' => true];
        }

        return ['kind' => 'mixed', 'php' => 'mixed', 'nullable' => $nullable];
    }

    /**
     * @return array{string, array<string, mixed>, bool}
     */
    private function resolveSchemaReference(string $name, array $document, array $classMap): array
    {
        $schemas = is_array($document['components']['schemas'] ?? null) ? $document['components']['schemas'] : [];
        $seen = [];
        $nullable = false;
        while (true) {
            if (isset($seen[$name])) {
                throw new InvalidArgumentException("cyclic schema reference: {$name}");
            }
            $seen[$name] = true;
            $schema = $schemas[$name] ?? null;
            if (!is_array($schema)) {
                throw new InvalidArgumentException("unknown schema reference: {$name}");
            }
            $nullable = $nullable || $this->schemaNullable($schema);
            if (isset($classMap[$name])) {
                return [$name, $schema, $nullable];
            }
            $ref = $schema['$ref'] ?? null;
            if (is_string($ref)) {
                $name = substr($ref, strlen('#/components/schemas/'));

                continue;
            }

            return [$name, $schema, $nullable];
        }
    }

    private function schemaType(array $schema): ?string
    {
        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            $types = array_values(array_filter(
                $type,
                static fn (mixed $item): bool => is_string($item) && $item !== 'null',
            ));
            $type = $types[0] ?? 'null';
        }
        if (is_string($type)) {
            return $type;
        }
        if (is_array($schema['properties'] ?? null)) {
            return 'object';
        }
        if (array_key_exists('items', $schema)) {
            return 'array';
        }
        if (is_array($schema['enum'] ?? null) && $schema['enum'] !== []) {
            foreach ($schema['enum'] as $value) {
                if (is_int($value)) {
                    return 'integer';
                }
                if (is_float($value)) {
                    return 'number';
                }
                if (is_bool($value)) {
                    return 'boolean';
                }
                if (is_string($value)) {
                    return 'string';
                }
            }
        }

        return null;
    }

    private function schemaNullable(array $schema): bool
    {
        if (($schema['nullable'] ?? false) === true) {
            return true;
        }
        $type = $schema['type'] ?? null;
        if ($type === 'null') {
            return true;
        }

        return is_array($type) && in_array('null', $type, true);
    }

    private function isDtoSchema(array $schema): bool
    {
        return $this->schemaType($schema) === 'object'
            && is_array($schema['properties'] ?? null)
            && $schema['properties'] !== [];
    }

    private function declarationType(array $info, bool $nullable): string
    {
        $php = (string) $info['php'];
        if ($php === 'mixed') {
            return 'mixed';
        }

        return $nullable ? '?' . $php : $php;
    }

    /** @param array<string, mixed> $info */
    private function fromArrayExpression(array $info, string $raw, bool $nullable): string
    {
        $value = $this->fromArrayNonNull($info, $raw);
        if ($nullable || (bool) $info['nullable']) {
            return '(' . $raw . ') === null ? null : (' . $value . ')';
        }

        return $value;
    }

    /** @param array<string, mixed> $info */
    private function fromArrayNonNull(array $info, string $raw): string
    {
        return match ($info['kind']) {
            'dto' => $info['php'] . '::fromArray((array) ' . $raw . ')',
            'scalar' => '(' . $info['php'] . ') ' . $raw,
            'array' => $this->fromArrayArray($info, $raw),
            'object' => '(array) ' . $raw,
            default => $raw,
        };
    }

    /** @param array<string, mixed> $info */
    private function fromArrayArray(array $info, string $raw): string
    {
        $item = $info['item'] ?? null;
        if (!is_array($item)) {
            return '(array) ' . $raw;
        }
        $itemValue = $this->fromArrayExpression($item, '$__item', (bool) $item['nullable']);
        if ($itemValue === '$__item') {
            return '(array) ' . $raw;
        }

        return 'array_map(static fn (mixed $__item): mixed => ' . $itemValue . ', (array) ' . $raw . ')';
    }

    /** @param array<string, mixed> $info */
    private function toArrayExpression(array $info, string $expression, bool $maybeNull): string
    {
        if ($info['kind'] === 'dto') {
            return '(' . $expression . ' === null ? null : ' . $expression . '->toArray())';
        }
        if ($info['kind'] === 'array' && is_array($info['item'] ?? null)) {
            $item = $info['item'];
            $itemExpression = $this->toArrayExpression($item, '$__item', true);
            if ($itemExpression !== '$__item') {
                $mapped = 'array_map(static fn (mixed $__item): mixed => ' . $itemExpression
                    . ', (array) ' . $expression . ')';

                return $maybeNull ? '(' . $expression . ' === null ? null : ' . $mapped . ')' : $mapped;
            }
        }

        return $expression;
    }

    private function scalarStringExpression(string $variable): string
    {
        return '(is_bool(' . $variable . ') ? (' . $variable . " ? 'true' : 'false') : (string) " . $variable . ')';
    }

    private function validateSchema(array $schema, array $document, string $context, array $seen = []): void
    {
        foreach (['oneOf', 'anyOf', 'allOf', 'not', 'discriminator', 'patternProperties', 'dependentSchemas', 'if', 'then', 'else'] as $unsupported) {
            if (array_key_exists($unsupported, $schema)) {
                throw new InvalidArgumentException("unsupported HTTP client schema construct '{$unsupported}' in {$context}");
            }
        }
        if (array_key_exists('additionalProperties', $schema) && $schema['additionalProperties'] !== false) {
            throw new InvalidArgumentException("unsupported HTTP client schema construct 'additionalProperties' in {$context}");
        }

        $ref = $schema['$ref'] ?? null;
        if ($ref !== null) {
            if (!is_string($ref) || !str_starts_with($ref, '#/components/schemas/')) {
                throw new InvalidArgumentException('unsupported schema reference ' . (is_string($ref) ? $ref : get_debug_type($ref)) . " in {$context}");
            }
            $name = substr($ref, strlen('#/components/schemas/'));
            $target = $document['components']['schemas'][$name] ?? null;
            if (!is_array($target)) {
                throw new InvalidArgumentException("unknown schema reference {$ref} in {$context}");
            }
            if (!isset($seen[$ref])) {
                $seen[$ref] = true;
                $this->validateSchema($target, $document, 'schema ' . $name, $seen);
            }
        }

        $type = $schema['type'] ?? null;
        if (is_array($type)) {
            if ($type === []) {
                throw new InvalidArgumentException("empty schema type list in {$context}");
            }
            $nonNull = [];
            foreach ($type as $item) {
                if (!is_string($item)) {
                    throw new InvalidArgumentException("invalid schema type in {$context}");
                }
                if ($item === 'null') {
                    continue;
                }
                if (!in_array($item, ['string', 'integer', 'number', 'boolean', 'array', 'object'], true)) {
                    throw new InvalidArgumentException("unsupported HTTP client schema type '{$item}' in {$context}");
                }
                $nonNull[$item] = true;
            }
            if (count($nonNull) > 1) {
                throw new InvalidArgumentException("unsupported union schema type in {$context}");
            }
        } elseif ($type !== null) {
            if (!is_string($type) || !in_array($type, ['string', 'integer', 'number', 'boolean', 'array', 'object', 'null'], true)) {
                throw new InvalidArgumentException('unsupported HTTP client schema type ' . (is_string($type) ? $type : get_debug_type($type)) . " in {$context}");
            }
        }

        if (array_key_exists('enum', $schema)) {
            if (!is_array($schema['enum'])) {
                throw new InvalidArgumentException("invalid enum in {$context}");
            }
            $valueTypes = [];
            foreach ($schema['enum'] as $value) {
                if ($value === null) {
                    continue;
                }
                if (!is_scalar($value)) {
                    throw new InvalidArgumentException("unsupported non-scalar enum value in {$context}");
                }
                $valueTypes[is_bool($value) ? 'boolean' : (is_int($value) || is_float($value) ? 'number' : 'string')] = true;
            }
            if (count($valueTypes) > 1) {
                throw new InvalidArgumentException("unsupported mixed enum value types in {$context}");
            }
        }

        if (array_key_exists('properties', $schema)) {
            if (!is_array($schema['properties'])) {
                throw new InvalidArgumentException("invalid properties schema in {$context}");
            }
            foreach ($schema['properties'] as $propertyName => $property) {
                if (!is_array($property)) {
                    throw new InvalidArgumentException("unsupported schema for property {$propertyName} in {$context}");
                }
                $this->validateSchema($property, $document, $context . '.' . $propertyName, $seen);
            }
        }
        if (array_key_exists('items', $schema)) {
            if (is_array($schema['items'])) {
                $this->validateSchema($schema['items'], $document, $context . '[]', $seen);
            } elseif ($schema['items'] !== false) {
                throw new InvalidArgumentException("unsupported items schema in {$context}");
            }
        }
    }

    private function identifier(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_]+/', '_', $value) ?? $value;
        $value = trim($value, '_');

        if ($value === '' || ctype_digit($value[0])) {
            $value = 'Value_' . $value;
        }
        return ucfirst($value);
    }

    private function className(string $value): string
    {
        $value = $this->identifier($value);
        if ($this->isReserved($value) || str_starts_with($value, '__')) {
            $value = 'Schema' . $value;
        }

        return $value;
    }

    private function phpIdentifier(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_]+/', '_', $value) ?? $value;
        $value = trim($value, '_');

        if ($value === '' || ctype_digit($value[0])) {
            $value = 'value_' . $value;
        }
        $value = lcfirst($value);
        if ($this->isReserved($value)) {
            $value = '_' . $value;
        }

        return $value;
    }

    private function isReserved(string $value): bool
    {
        return in_array(strtolower($value), self::PHP_RESERVED, true);
    }

    private function uniqueName(string $base, array &$used): string
    {
        $candidate = $base;
        $suffix = 2;
        while (isset($used[strtolower($candidate)])) {
            $candidate = $base . $suffix++;
        }
        $used[strtolower($candidate)] = true;

        return $candidate;
    }
}
