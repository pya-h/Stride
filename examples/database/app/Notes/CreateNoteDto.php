<?php

declare(strict_types=1);

namespace Example\Database\Notes;

use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\MinLength;

final readonly class CreateNoteDto
{
    public function __construct(
        #[MinLength(1)]
        #[MaxLength(500)]
        public string $body,
    ) {
    }
}
