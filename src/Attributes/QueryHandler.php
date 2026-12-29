<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class QueryHandler
{
    /**
     * @param class-string $query
     */
    public function __construct(public string $query) {}
}
