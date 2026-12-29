<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class GeneratorContext
{
    /**
     * @param array<string, mixed> $config
     * @param list<DiscoveredClass> $discovered classes found in the configured source paths
     * @param array<string, string> $serviceTypes injectable type => worker-scoped implementation
     */
    public function __construct(
        public string $root,
        public array $config,
        public array $discovered,
        public Diagnostics $diagnostics,
        public array $serviceTypes = [],
    ) {}
}
