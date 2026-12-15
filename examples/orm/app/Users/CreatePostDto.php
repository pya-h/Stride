<?php

declare(strict_types=1);

namespace Example\Orm\Users;

use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\MinLength;

final readonly class CreatePostDto
{
    public function __construct(
        #[MinLength(1), MaxLength(200)]
        public string $title,
    ) {
    }
}
