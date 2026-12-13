<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class HandlerBinding
{
    public function __construct(
        public string $kind,
        public string $parameter,
        public string $type,
        public bool $nullable = false,
        public bool $hasDefault = false,
        public mixed $default = null,
        public ?string $name = null,
        public ?string $dto = null,
        public ?string $provider = null,
        public ?string $enum = null,
    ) {}
}
