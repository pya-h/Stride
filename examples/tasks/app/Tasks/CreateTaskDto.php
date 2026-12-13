<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

use Stride\Validation\Attributes\MinLength;

final readonly class CreateTaskDto
{
    public function __construct(
        #[MinLength(3)]
        public string $title,
        public Priority $priority = Priority::Medium,
    ) {}
}
