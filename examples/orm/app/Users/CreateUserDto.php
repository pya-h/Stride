<?php

declare(strict_types=1);

namespace Example\Orm\Users;

use Stride\Validation\Attributes\Email;
use Stride\Validation\Attributes\Max;
use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\Min;
use Stride\Validation\Attributes\MinLength;

final readonly class CreateUserDto
{
    public function __construct(
        #[MinLength(2), MaxLength(100)]
        public string $name,

        #[Email]
        public string $email,

        #[Min(18), Max(120)]
        public int $age = 18,
    ) {
    }
}
