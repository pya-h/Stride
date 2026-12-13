<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class ModuleDefinition
{
    /**
     * @param class-string $class
     * @param list<class-string> $imports
     * @param list<class-string> $controllers
     * @param list<class-string> $providers
     * @param array<class-string, class-string> $bindings
     * @param list<class-string> $exports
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
