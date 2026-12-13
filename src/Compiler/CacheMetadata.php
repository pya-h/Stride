<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class CacheMetadata
{
    public function __construct(
        public int $maxAge = 0,
        public bool $public = false,
        public bool $etag = false,
    ) {}
}
