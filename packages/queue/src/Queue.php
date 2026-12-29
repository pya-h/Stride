<?php

declare(strict_types=1);

namespace Stride\Queue;

final readonly class Queue
{
    public function __construct(
        private QueueDriver $driver,
        private JobCatalog $catalog,
    ) {}

    public function dispatch(object $job): string
    {
        $encoded = $this->catalog->encode($job);
        $id = bin2hex(random_bytes(16));
        $this->driver->enqueue($id, $encoded['queue'], $encoded['job'], $encoded['payload'], time());

        return $id;
    }
}
