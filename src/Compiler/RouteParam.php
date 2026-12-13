<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class RouteParam
{
    public function __construct(
        public string $name,
        public string $type,
        public bool $optional,
        public bool $hasDefault,
        public mixed $default,
        public ?int $min = null,
        public ?int $max = null,
    ) {}
}
