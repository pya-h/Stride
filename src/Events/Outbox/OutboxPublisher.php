<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

final readonly class OutboxPublisher
{
    public function __construct(
        private OutboxStore $store,
        private EventSerializer $serializer,
    ) {}

    public function publish(object $event): void
    {
        $this->store->add($this->serializer->serialize($event));
    }
}
