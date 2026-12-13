<?php

declare(strict_types=1);

namespace Stride\Validation\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class MaxLength
{
    public function __construct(public int $value) {}
}
