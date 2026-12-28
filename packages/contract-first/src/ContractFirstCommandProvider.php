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
        if (($document['openapi'] ?? null) !== '3.0.3' && ($document['openapi'] ?? null) !== '3.1.0') {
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

        foreach ((new ContractGenerator())->generate($document, $namespace) as $relative => $source) {
            $path = $out . '/' . $relative;
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
                fwrite(STDERR, 'error: cannot create ' . dirname($path) . "\n");

                return 1;
            }
            if (file_put_contents($path, $source) === false) {
                fwrite(STDERR, "error: cannot write {$path}\n");

                return 1;
            }
        }

        echo "generated contract scaffolds in {$out}\n";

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
        $drift = $this->routeDrift(is_array($contract['paths'] ?? null) ? $contract['paths'] : [], is_array($implementation['paths'] ?? null) ? $implementation['paths'] : []);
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
    private function routeDrift(array $contractPaths, array $implementationPaths): array
    {
        $drift = [];
        $contractRoutes = $this->routeOperations($contractPaths);
        $implementationRoutes = $this->routeOperations($implementationPaths);
        foreach (array_diff(array_keys($contractRoutes), array_keys($implementationRoutes)) as $route) {
            $drift[] = "missing implementation route {$route}";
        }
        foreach (array_diff(array_keys($implementationRoutes), array_keys($contractRoutes)) as $route) {
            $drift[] = "implementation route {$route} is absent from contract";
        }

        return $drift;
    }

    /** @return array<string, true> */
    private function routeOperations(array $paths): array
    {
        $routes = [];
        foreach ($paths as $path => $operations) {
            if (!is_string($path) || !is_array($operations)) {
                continue;
            }
            foreach ($operations as $method => $operation) {
                if (is_string($method) && is_array($operation) && in_array(strtolower($method), ['get', 'post', 'put', 'patch', 'delete'], true)) {
                    $routes[strtolower($method) . ' ' . $this->normalizedPath((string) $path)] = true;
                }
            }
        }

        return $routes;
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
