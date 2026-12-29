<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

interface EventBroker
{
    public function publish(OutboxMessage $message): void;
}
