<?php

declare(strict_types=1);

namespace Stride\ContractFirst;

final class ContractGenerator
{
    /** @return array<string, string> */
    public function generate(array $document, string $namespace): array
    {
        $namespace = rtrim($namespace, '\\');
        $files = [];
        $schemas = $document['components']['schemas'] ?? [];
        if (is_array($schemas)) {
            foreach ($schemas as $name => $schema) {
                if (!is_string($name) || !is_array($schema)) {
                    continue;
                }
                $class = $this->identifier($name);
                $files['Dtos/' . $class . '.php'] = $this->dtoSource($namespace . '\\Dtos', $class, $schema);
            }
        }

        $files['ContractController.php'] = $this->controllerSource($namespace, $document['paths'] ?? []);

        return $files;
    }

    private function dtoSource(string $namespace, string $class, array $schema): string
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = array_fill_keys(is_array($schema['required'] ?? null) ? $schema['required'] : [], true);
        $parameters = [];
        foreach ($properties as $name => $property) {
            if (!is_string($name) || !is_array($property)) {
                continue;
            }
            $phpName = $this->phpIdentifier($name);
            $type = $this->phpType($property);
            $isRequired = isset($required[$name]);
            $parameters[] = '        public ' . ($isRequired ? $type : '?' . $type) . ' $' . $phpName
                . ($isRequired ? '' : ' = null') . ',';
        }
        $constructor = $parameters === [] ? '' : "\n" . implode("\n", $parameters);

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n"
            . "final class {$class}\n{\n"
            . "    public function __construct({$constructor}\n    ) {}\n}\n";
    }

    private function controllerSource(string $namespace, mixed $paths): string
    {
        $methods = [];
        if (is_array($paths)) {
            foreach ($paths as $path => $operations) {
                if (!is_string($path) || !is_array($operations)) {
                    continue;
                }
                foreach ($operations as $method => $operation) {
                    if (!is_string($method) || !is_array($operation)) {
                        continue;
                    }
                    $method = strtolower($method);
                    if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true)) {
                        continue;
                    }
                    $attribute = ucfirst($method);
                    $operationId = is_string($operation['operationId'] ?? null) ? $operation['operationId'] : $method . str_replace(['/', '{', '}'], ['', '', ''], $path);
                    $handler = $this->phpIdentifier($operationId);
                    $methods[] = "    #[{$attribute}('" . str_replace("'", "\\'", $this->routePath($path)) . "')]\n"
                        . "    #[Returns(200)]\n"
                        . "    public function {$handler}(): array\n"
                        . "    {\n"
                        . "        // TODO: implement this contract operation.\n"
                        . "        return [];\n"
                        . "    }\n";
                }
            }
        }

        $body = $methods === [] ? '' : "\n" . implode("\n", $methods);

        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\n"
            . "use Stride\\Attributes\\Controller;\n"
            . "use Stride\\Attributes\\Delete;\n"
            . "use Stride\\Attributes\\Get;\n"
            . "use Stride\\Attributes\\Patch;\n"
            . "use Stride\\Attributes\\Post;\n"
            . "use Stride\\Attributes\\Put;\n"
            . "use Stride\\Attributes\\Returns;\n\n"
            . "#[Controller('/')]\n"
            . "final class ContractController\n{\n{$body}}\n";
    }

    private function routePath(string $path): string
    {
        return preg_replace('/\{([^}:]+)(:[^}]*)?\}/', '{$1}', $path) ?? $path;
    }

    private function phpType(array $schema): string
    {
        return match ($schema['type'] ?? null) {
            'integer' => 'int',
            'number' => 'float',
            'boolean' => 'bool',
            'array' => 'array',
            default => 'string',
        };
    }

    private function identifier(string $name): string
    {
        $identifier = preg_replace('/[^A-Za-z0-9_]/', '_', $name) ?? $name;
        if ($identifier === '' || ctype_digit($identifier[0])) {
            $identifier = 'Schema_' . $identifier;
        }

        return ucfirst(str_replace(' ', '', ucwords(str_replace('_', ' ', $identifier))));
    }

    private function phpIdentifier(string $name): string
    {
        $identifier = preg_replace('/[^A-Za-z0-9_]/', '_', $name) ?? $name;
        if ($identifier === '' || ctype_digit($identifier[0])) {
            $identifier = '_' . $identifier;
        }

        return lcfirst($identifier);
    }
}
