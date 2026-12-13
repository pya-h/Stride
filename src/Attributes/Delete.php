<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Delete implements RouteVerb
{
    public function __construct(public string $path = '') {}

    public function path(): string
    {
        return $this->path;
    }
}
