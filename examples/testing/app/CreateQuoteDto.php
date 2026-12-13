<?php

declare(strict_types=1);

namespace Example\Testing;

use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\MinLength;

final readonly class CreateQuoteDto
{
    public function __construct(
        #[MinLength(1), MaxLength(100)]
        public string $author,
        #[MinLength(5), MaxLength(500)]
        public string $text,
    ) {}
}
