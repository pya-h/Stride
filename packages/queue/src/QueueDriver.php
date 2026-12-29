<?php

declare(strict_types=1);

namespace Stride\Queue;

/**
 * At-least-once storage contract. reserve() increments attempts only when it
 * successfully acquires a lease; all completion operations reject stale owners.
 */
interface QueueDriver
{
    public function enqueue(string $id, string $queue, string $job, string $payload, int $availableAt): void;

    public function reserve(string $queue, string $worker, int $leaseSeconds): ?QueueMessage;

    public function acknowledge(string $id, string $worker): void;

    public function release(string $id, string $worker, int $availableAt, string $error): void;

    public function fail(string $id, string $worker, int $failedAt, string $error): void;
}
