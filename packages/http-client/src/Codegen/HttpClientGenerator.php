<?php

declare(strict_types=1);

namespace Stride\HttpClient\Codegen;

final class HttpClientGenerator
{
    /** @return array<string, string> */
    public function generate(array $document, string $namespace, string $clientName = 'ApiClient'): array
    {
        $namespace = rtrim($namespace, '\\');
        $schemas = $document['components']['schemas'] ?? [];
        $files = [];

        if (is_array($schemas)) {
            foreach ($schemas as $name => $schema) {
                if (!is_array($schema)) {
                    continue;
                }
                $class = $this->identifier((string) $name);
                $files['Dtos/' . $class . '.php'] = $this->dtoSource($namespace . '\\Dtos', $class, $schema);
            }
        }
        $files['HttpClientException.php'] = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nfinal class HttpClientException extends \\RuntimeException\n{\n"
            . "    public function __construct(string \$message, public readonly int \$status, public readonly mixed \$responseBody)\n"
            . "    {\n        parent::__construct(\$message);\n    }\n}\n";

        $files[$clientName . '.php'] = $this->clientSource(
            $namespace,
            $clientName,
            $document['paths'] ?? [],
            is_array($schemas) ? array_keys($schemas) : [],
        );

        return $files;
    }

    private function dtoSource(string $namespace, string $class, array $schema): string
    {
        $properties = $schema['properties'] ?? [];
        $required = array_fill_keys(is_array($schema['required'] ?? null) ? $schema['required'] : [], true);
        $params = [];
        $assignments = [];
        $array = [];

        if (is_array($properties)) {
            foreach ($properties as $name => $property) {
                if (!is_array($property)) {
                    continue;
                }
                $phpName = $this->phpIdentifier((string) $name);
                $type = $this->phpType($property);
                $isRequired = isset($required[$name]);
                $propertyType = $isRequired ? $type : '?' . $type;
                $params[] = '        public ' . $propertyType . ' $' . $phpName . ($isRequired ? '' : ' = null') . ',';
                $raw = '$data[' . var_export((string) $name, true) . '] ?? null';
                $converted = match ($type) {
                    'int' => '(int) ' . $raw,
                    'float' => '(float) ' . $raw,
                    'bool' => '(bool) ' . $raw,
                    'array' => '(array) ' . $raw,
                    default => '(string) ' . $raw,
                };
                $assignments[] = '            ' . $phpName . ': ' . ($isRequired ? $converted : '(' . $raw . ' === null ? null : ' . $converted . ')') . ',';
                $array[] = '            ' . var_export((string) $name, true) . ' => $this->' . $phpName . ',';
            }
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

    private function clientSource(string $namespace, string $clientName, mixed $paths, array $schemaNames): string
    {
        $methods = [];
        if (is_array($paths)) {
            foreach ($paths as $path => $operations) {
                if (!is_array($operations)) {
                    continue;
                }
                foreach ($operations as $method => $operation) {
                    if (!is_array($operation) || !is_string($method)) {
                        continue;
                    }
                    if (!in_array(strtolower($method), ['get', 'post', 'put', 'patch', 'delete'], true)) {
                        continue;
                    }
                    $pathParameters = is_array($operations['parameters'] ?? null) ? $operations['parameters'] : [];
                    $operationParameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];
                    $operation['parameters'] = $this->mergeParameters($pathParameters, $operationParameters);
                    $methods[] = $this->methodSource((string) $path, strtolower($method), $operation, $schemaNames);
                }
            }
        }

        $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n";
        $source .= "final class {$clientName}\n{\n";
        $source .= "    /** @var null|\\Closure(string,string,array<string,string>,mixed):array{status:int,headers:array<string,string>,body:mixed} */\n";
        $source .= "    private ?\\Closure \$transport;\n\n";
        $source .= "    public function __construct(private readonly string \$baseUrl, ?\\Closure \$transport = null)\n";
        $source .= "    {\n        \$this->transport = \$transport;\n    }\n\n";
        $source .= implode("\n\n", $methods);
        $source .= "\n}\n";

        return $source;
    }

    /** @param list<mixed> $pathParameters @param list<mixed> $operationParameters @return list<mixed> */
    private function mergeParameters(array $pathParameters, array $operationParameters): array
    {
        $merged = [];
        foreach ([...$pathParameters, ...$operationParameters] as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }
            $key = (string) ($parameter['in'] ?? '') . ':' . (string) ($parameter['name'] ?? '');
            $merged[$key] = $parameter;
        }

        return array_values($merged);
    }

    private function methodSource(string $path, string $method, array $operation, array $schemaNames): string
    {
        $operationId = $this->identifier((string) ($operation['operationId'] ?? $method . '_' . str_replace(['/', '{', '}'], ['_', '', ''], $path)));
        $operationId = lcfirst($operationId);
        $parameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];
        $args = [];
        foreach ($parameters as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }
            $name = $this->phpIdentifier((string) ($parameter['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $args[] = $this->parameterPhpType($parameter) . ' $' . $name;
        }
        $requestSchema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        if (is_array($requestSchema)) {
            $args[] = 'mixed $body';
        }

        $returnRef = $this->successfulResponseSchema($operation);
        $returnType = $this->responsePhpType($returnRef, $schemaNames);
        $source = "    public function {$operationId}(" . implode(', ', $args) . '): ' . $returnType . "\n    {\n";
        $source .= "        \$uri = \$this->baseUrl . '" . str_replace("'", "\\'", $path) . "';\n";
        $query = [];
        foreach ($parameters as $parameter) {
            if (!is_array($parameter)) {
                continue;
            }
            $name = $this->phpIdentifier((string) ($parameter['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $location = (string) ($parameter['in'] ?? 'query');
            if ($location === 'path') {
                $source .= "        \$uri = str_replace('{" . addslashes((string) $parameter['name']) . "}', rawurlencode((string) \$" . $name . "), \$uri);\n";
            } elseif ($location === 'query') {
                $query[] = $parameter;
            }
        }
        if ($query !== []) {
            $source .= "        \$query = [];\n";
            foreach ($query as $parameter) {
                $name = $this->phpIdentifier((string) ($parameter['name'] ?? ''));
                $source .= '        $query[' . var_export((string) ($parameter['name'] ?? ''), true) . '] = $' . $name . ";\n";
            }
            $source .= "        \$uri .= (str_contains(\$uri, '?') ? '&' : '?') . http_build_query(\$query);\n";
        }
        $source .= "        \$headers = [];\n";
        $source .= "        \$response = (\$this->transport ?? static function (string \$method, string \$uri, array \$headers, mixed \$body): array {\n";
        $source .= "            if (\$body !== null) {\n                \$headers['Content-Type'] = 'application/json';\n            }\n";
        $source .= "            \$streamHeaders = [];\n";
        $source .= "            foreach (\$headers as \$name => \$value) {\n                \$streamHeaders[] = \$name . ': ' . \$value;\n";
        $source .= "            }\n";
        $source .= "            \$context = stream_context_create(['http' => ['method' => \$method, 'header' => implode(\"\\r\\n\", \$streamHeaders), 'content' => \$body === null ? '' : json_encode(\$body, JSON_THROW_ON_ERROR), 'ignore_errors' => true]]);\n";
        $source .= "            \$raw = file_get_contents(\$uri, false, \$context);\n";
        $source .= "            \$status = 0;\n";
        $source .= "            foreach (\$http_response_header ?? [] as \$header) {\n";
        $source .= "                if (preg_match('/^HTTP\\/\\S+\\s+(\\d+)/', \$header, \$match)) {\n                    \$status = (int) \$match[1];\n                }\n";
        $source .= "            }\n";
        $source .= "            \$decoded = json_decode((string) \$raw, true);\n";
        $source .= "            return ['status' => \$status, 'headers' => [], 'body' => json_last_error() === JSON_ERROR_NONE ? \$decoded : (string) \$raw];\n";
        $source .= "        })('" . strtoupper($method) . "', \$uri, \$headers, " . (is_array($requestSchema) ? '$body' : 'null') . ");\n";
        $source .= "        if (\$response['status'] < 200 || \$response['status'] >= 300) {\n";
        $source .= "            throw new HttpClientException('HTTP request failed', \$response['status'], \$response['body']);\n";
        $source .= "        }\n";
        if ($returnType !== 'mixed' && str_starts_with($returnType, 'Dtos\\')) {
            $source .= '        return ' . $returnType . "::fromArray((array) \$response['body']);\n";
        } elseif ($returnType === 'array') {
            $source .= "        return (array) \$response['body'];\n";
        } else {
            $source .= "        return \$response['body'];\n";
        }
        $source .= '    }';

        return $source;
    }

    private function parameterPhpType(array $parameter): string
    {
        $schema = $parameter['schema'] ?? [];

        return is_array($schema) ? $this->phpType($schema) : 'string';
    }

    private function successfulResponseSchema(array $operation): mixed
    {
        foreach ($operation['responses'] ?? [] as $status => $response) {
            if ((int) $status < 200 || (int) $status >= 300 || !is_array($response)) {
                continue;
            }
            return $response['content']['application/json']['schema'] ?? null;
        }

        return null;
    }

    private function responsePhpType(mixed $schema, array $schemaNames): string
    {
        if (!is_array($schema)) {
            return 'mixed';
        }
        $ref = $schema['$ref'] ?? null;
        if (is_string($ref) && str_starts_with($ref, '#/components/schemas/')) {
            $name = substr($ref, strlen('#/components/schemas/'));
            if (in_array($name, $schemaNames, true)) {
                return 'Dtos\\' . $this->identifier($name);
            }
        }

        return match ($schema['type'] ?? null) {
            'array' => 'array',
            'object' => 'array',
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'string' => 'string',
            default => 'mixed',
        };
    }

    private function phpType(array $schema): string
    {
        return match ($schema['type'] ?? null) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'array' => 'array',
            'object' => 'array',
            default => 'string',
        };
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

    private function phpIdentifier(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_]+/', '_', $value) ?? $value;
        $value = trim($value, '_');

        if ($value === '' || ctype_digit($value[0])) {
            $value = 'value_' . $value;
        }

        return strtolower($value[0]) . substr($value, 1);
    }
}
