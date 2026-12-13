<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class UrlDefinition
{
    /** @param array<string, array{optional: bool, default?: mixed}> $params */
    public function __construct(
        public string $name,
        public string $path,
        public array $params,
    ) {}
}
