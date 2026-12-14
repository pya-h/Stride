<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class ServiceDefinition
{
    /** @var list<Dependency> */
    public array $dependencies = [];

    /** marked lazy by providers.auto_lazy rather than by #[Provider(lazy: true)] */
    public bool $autoLazy = false;

    /** @param class-string $class @param class-string $module */
    public function __construct(
        public readonly string $class,
        public readonly string $module,
        public string $kind = 'provider',
        public bool $lazy = false,
        public string $scope = 'worker',
        public ?string $file = null,
        public ?int $line = null,
    ) {}

    public function isWorker(): bool
    {
        return $this->scope === 'worker';
    }
}
