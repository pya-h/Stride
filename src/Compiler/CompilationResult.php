<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class CompilationResult
{
    /**
     * @param array<string, string> $extraArtifacts root-relative path => contents,
     *        produced by configured generators (see Generator)
     */
    public function __construct(
        public Graph $graph,
        public Diagnostics $diagnostics,
        public string $namespace,
        public string $appClass,
        public string $appFile,
        public string $routesJson,
        public string $manifestFile,
        public string $preloadFile,
        public array $extraArtifacts = [],
    ) {}

    public function ok(): bool
    {
        return !$this->diagnostics->hasErrors();
    }
}
