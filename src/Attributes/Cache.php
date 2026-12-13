<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Cache
{
    public function __construct(
        public int $maxAge = 0,
        public bool $public = false,
        public bool $etag = false,
    ) {}
}
