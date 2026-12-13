<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class ParsedPath
{
    /** @param list<RouteParam> $params */
    public function __construct(
        public string $path,
        public string $shape,
        public array $params,
    ) {}
}
