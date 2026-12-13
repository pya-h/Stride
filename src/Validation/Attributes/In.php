<?php

declare(strict_types=1);

namespace Stride\Validation\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final readonly class In
{
    /** @param list<scalar> $values */
    public function __construct(public array $values) {}
}
