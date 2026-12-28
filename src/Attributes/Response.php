<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

/**
 * @deprecated Use Stride\Attributes\Returns instead; this attribute is kept for compatibility.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Response
{
    public function __construct(
        public int $status = 200,
        public ?string $shape = null,
        public ?string $contentType = null,
    ) {}
}
