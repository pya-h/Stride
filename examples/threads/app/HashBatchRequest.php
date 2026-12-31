<?php

declare(strict_types=1);

namespace Example\Threads;

use Stride\Validation\Attributes\Max;
use Stride\Validation\Attributes\Min;

final readonly class HashBatchRequest
{
    /**
     * @param list<string> $labels
     */
    public function __construct(
        public array $labels,
        #[Min(1)]
        #[Max(100_000)]
        public int $rounds = 1_000,
    ) {}
}
