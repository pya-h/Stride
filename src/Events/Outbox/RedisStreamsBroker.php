<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

use RuntimeException;

final readonly class RedisStreamsBroker implements EventBroker
{
    public function __construct(
        private object $redis,
        private string $stream,
    ) {}

    public function publish(OutboxMessage $message): void
    {
        if (!method_exists($this->redis, 'xAdd')) {
            throw new RuntimeException('The Redis client must provide xAdd().');
        }

        $payload = json_encode([
            'id' => $message->id,
            'event' => $message->eventClass,
            'payload' => $message->payload,
            'headers' => $message->headers,
            'created_at' => $message->createdAt,
            'available_at' => $message->availableAt,
            'attempts' => $message->attempts,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->redis->xAdd($this->stream, '*', ['payload' => $payload]);
    }
}
