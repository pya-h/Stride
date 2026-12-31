<?php

declare(strict_types=1);

namespace Example\Threads\Tasks;

/** Immutable result DTO returned from parallel workers. */
final readonly class HashWorkResult
{
    public function __construct(
        public string $label,
        public string $digest,
        public int $pid,
    ) {}
}
