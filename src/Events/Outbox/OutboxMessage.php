<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

final readonly class OutboxMessage
{
    /**
     * @param class-string $eventClass
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $eventClass,
        public string $payload,
        public array $headers,
        public int $createdAt,
        public int $availableAt,
        public int $attempts = 0,
        public ?string $id = null,
    ) {}
}
