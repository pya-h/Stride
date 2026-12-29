<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class ScheduledMethodDefinition
{
    /** @param class-string $provider */
    public function __construct(
        public string $provider,
        public string $method,
        public string $expression,
        public bool $acceptsContext,
        public ?string $file = null,
        public ?int $line = null,
    ) {}

    public function id(): string
    {
        return $this->provider . '::' . $this->method;
    }
}
