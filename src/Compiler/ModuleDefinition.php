<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class ModuleDefinition
{
    /**
     * @param list<string> $imports
     * @param list<string> $controllers
     * @param list<string> $providers
     * @param array<string, string> $bindings
     * @param list<string> $exports
     */
    public function __construct(
        public readonly string $class,
        public readonly array $imports,
        public readonly array $controllers,
        public readonly array $providers,
        public readonly array $bindings,
        public readonly array $exports,
        public ?string $file = null,
        public ?int $line = null,
    ) {}
}
