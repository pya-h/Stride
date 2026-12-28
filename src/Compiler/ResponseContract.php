<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class ResponseContract
{
    public function __construct(
        public int $status,
        public ?string $shape = null,
        public ?string $contentType = null,
        public bool $inferred = false,
    ) {}
}
