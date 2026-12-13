<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class ThrowMapping
{
    public function __construct(
        public string $exception,
        public int $status,
        public string $code,
        public ?string $message,
        public ?string $file = null,
        public ?int $line = null,
    ) {}
}
