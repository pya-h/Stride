<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

use Stride\Events\EventBus;
use Throwable;

final readonly class OutboxWorker
{
    public function __construct(
        private OutboxStore $store,
        private EventSerializer $serializer,
        private EventBus $events,
        private int $maxAttempts = 5,
        private int $retryBaseSeconds = 1,
    ) {}

    public function runOnce(string $owner, int $limit = 100): int
    {
        $processed = 0;
        foreach ($this->store->claim($owner, $limit, 60) as $message) {
            $processed++;
            try {
                $event = $this->serializer->deserialize($message);
                $this->events->publish($event);
                $this->store->acknowledge((string) $message->id);
            } catch (Throwable $error) {
                $attempts = $message->attempts + 1;
                if ($attempts >= $this->maxAttempts) {
                    $this->store->fail((string) $message->id, $attempts, $error->getMessage());

                    continue;
                }

                $delay = min(3_600, $this->retryBaseSeconds * (2 ** ($attempts - 1)));
                $this->store->retry(
                    (string) $message->id,
                    $attempts,
                    time() + $delay,
                    $error->getMessage(),
                );
            }
        }

        return $processed;
    }
}
