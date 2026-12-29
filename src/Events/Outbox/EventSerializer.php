<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

interface EventSerializer
{
    public function serialize(object $event): OutboxMessage;

    public function deserialize(OutboxMessage $message): object;
}
