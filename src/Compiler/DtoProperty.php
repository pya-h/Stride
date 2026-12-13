<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class DtoProperty
{
    /**
     * @param list<array{rule: string, arg: mixed}> $rules
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public bool $hasDefault,
        public mixed $default,
        public ?string $enumClass = null,
        public array $rules = [],
    ) {}
}
