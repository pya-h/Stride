<?php

declare(strict_types=1);

namespace Stride\Queue;

final readonly class QueueMessage
{
    public function __construct(
        public string $id,
        public string $queue,
        public string $job,
        public string $payload,
        public int $attempts,
    ) {}
}
