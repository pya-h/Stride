<?php

declare(strict_types=1);

namespace Example\Testing;

/**
 * The JSON shape of a quote in a single-quote response.
 */
final readonly class QuoteDto
{
    public function __construct(
        public int $id,
        public string $author,
        public string $text,
    ) {}
}
