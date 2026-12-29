<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

use Throwable;

final readonly class BrokerOutboxWorker
{
    public function __construct(
        private OutboxStore $store,
        private EventBroker $broker,
        private int $maxAttempts = 5,
        private int $retryBaseSeconds = 1,
    ) {}

    public function runOnce(string $owner, int $limit = 100): int
    {
        $processed = 0;
        foreach ($this->store->claim($owner, $limit, 60) as $message) {
            $processed++;
            try {
                $this->broker->publish($message);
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
