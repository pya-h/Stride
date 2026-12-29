<?php

declare(strict_types=1);

namespace Stride\Queue;

final readonly class QueueWorkResult
{
    public function __construct(
        public string $id,
        public string $outcome,
        public ?string $error = null,
    ) {}
}
