<?php

declare(strict_types=1);

namespace Stride\Server;

/**
 * Post-fork worker lifecycle hooks. Connection pools, sockets and event-loop
 * resources must be created in onWorkerStart() so they are never shared across
 * forked worker processes.
 */
interface WorkerLifecycle
{
    public function onWorkerStart(int $workerId): void;

    public function onWorkerStop(int $workerId): void;
}
