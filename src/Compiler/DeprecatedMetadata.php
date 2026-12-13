<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class DeprecatedMetadata
{
    public function __construct(public ?string $replacedBy = null) {}
}
