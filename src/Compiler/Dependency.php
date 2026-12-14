<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class Dependency
{
    public function __construct(
        public readonly string $parameter,
        public readonly string $type,
        public string $target = '',
        public string $kind = 'service',
        public ?string $file = null,
        public ?int $line = null,
        public bool $proxy = false,
    ) {}
}
