<?php

declare(strict_types=1);

namespace Stride\Engine;

final readonly class EngineChoice
{
    public function __construct(
        public Engine $engine,
        public string $requested,
        public ?string $fallbackReason = null,
    ) {}
}
