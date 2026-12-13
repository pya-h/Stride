<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class DiscoveredClass
{
    public function __construct(
        public string $class,
        public string $file,
        public int $line,
        public string $kind,
    ) {}
}
