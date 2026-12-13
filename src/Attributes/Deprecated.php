<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Deprecated
{
    public function __construct(public ?string $replacedBy = null) {}
}
