<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

use Stride\Validation\Attributes\MinLength;

final readonly class UpdateTaskDto
{
    public function __construct(
        public ?bool $done = null,
        #[MinLength(3)]
        public ?string $title = null,
    ) {}
}
