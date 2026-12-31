<?php

declare(strict_types=1);

namespace Example\Threads\Tasks;

/** Immutable value DTO safely transferable across processes or OS threads. */
final readonly class HashWorkInput
{
    public function __construct(
        public string $label,
        public string $payload,
        public int $rounds = 5_000,
    ) {}
}
