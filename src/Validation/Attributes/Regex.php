<?php

declare(strict_types=1);

namespace Stride\Validation\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class Regex
{
    public function __construct(public string $pattern) {}
}
