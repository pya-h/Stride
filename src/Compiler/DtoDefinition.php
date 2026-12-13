<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class DtoDefinition
{
    /** @param list<DtoProperty> $properties */
    public function __construct(
        public string $class,
        public array $properties,
        public ?string $file = null,
        public ?int $line = null,
    ) {}
}
