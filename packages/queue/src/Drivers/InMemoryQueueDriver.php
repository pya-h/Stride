<?php

declare(strict_types=1);

namespace Stride\Queue\Drivers;

use InvalidArgumentException;
use Stride\Queue\QueueDriver;
use Stride\Queue\QueueLeaseException;
use Stride\Queue\QueueMessage;

final class InMemoryQueueDriver implements QueueDriver
{
    /** @var array<string, array{id: string, queue: string, job: string, payload: string, attempts: int, available_at: int, reserved_by: ?string, reserved_until: ?int, failed_at: ?int, last_error: ?string}> */
    private array $messages = [];

    public function enqueue(string $id, string $queue, string $job, string $payload, int $availableAt): void
    {
        if ($id === '' || strlen($id) > 64 || $queue === '' || strlen($queue) > 128 || $job === '' || strlen($job) > 512) {
            throw new InvalidArgumentException('Queue message id, queue and job type must fit their storage limits.');
        }
        if (isset($this->messages[$id])) {
            throw new InvalidArgumentException('Duplicate queue message id: ' . $id);
        }
        $this->messages[$id] = [
            'id' => $id,
            'queue' => $queue,
            'job' => $job,
            'payload' => $payload,
            'attempts' => 0,
            'available_at' => $availableAt,
            'reserved_by' => null,
            'reserved_until' => null,
            'failed_at' => null,
            'last_error' => null,
        ];
    }

    public function reserve(string $queue, string $worker, int $leaseSeconds): ?QueueMessage
    {
        if ($queue === '' || $worker === '' || strlen($worker) > 255 || $leaseSeconds < 1) {
            throw new InvalidArgumentException('Queue name and worker must be valid, and lease must be positive.');
        }
        $now = time();
        $selectedId = null;
        $selectedAt = null;
        foreach ($this->messages as $id => $message) {
            if ($message['queue'] !== $queue
                || $message['failed_at'] !== null
                || $message['available_at'] > $now
                || ($message['reserved_until'] !== null && $message['reserved_until'] > $now)) {
                continue;
            }
            if ($selectedId === null || $message['available_at'] < $selectedAt) {
                $selectedId = $id;
                $selectedAt = $message['available_at'];
            }
        }
        if ($selectedId === null) {
            return null;
        }

        $this->messages[$selectedId]['attempts']++;
        $this->messages[$selectedId]['reserved_by'] = $worker;
        $this->messages[$selectedId]['reserved_until'] = self::addSeconds($now, $leaseSeconds);
        $message = $this->messages[$selectedId];

        return new QueueMessage($selectedId, $queue, $message['job'], $message['payload'], $message['attempts']);
    }

    public function acknowledge(string $id, string $worker): void
    {
        $this->assertOwner($id, $worker);
        unset($this->messages[$id]);
    }

    public function release(string $id, string $worker, int $availableAt, string $error): void
    {
        $this->assertOwner($id, $worker);
        $this->messages[$id]['available_at'] = $availableAt;
        $this->messages[$id]['reserved_by'] = null;
        $this->messages[$id]['reserved_until'] = null;
        $this->messages[$id]['last_error'] = $error;
    }

    public function fail(string $id, string $worker, int $failedAt, string $error): void
    {
        $this->assertOwner($id, $worker);
        $this->messages[$id]['failed_at'] = $failedAt;
        $this->messages[$id]['reserved_by'] = null;
        $this->messages[$id]['reserved_until'] = null;
        $this->messages[$id]['last_error'] = $error;
    }

    /** @return list<array{id:string,queue:string,job:string,payload:string,attempts:int,available_at:int,failed_at:?int,last_error:?string}> */
    public function messages(): array
    {
        $messages = [];
        foreach ($this->messages as $message) {
            $messages[] = [
                'id' => $message['id'],
                'queue' => $message['queue'],
                'job' => $message['job'],
                'payload' => $message['payload'],
                'attempts' => $message['attempts'],
                'available_at' => $message['available_at'],
                'failed_at' => $message['failed_at'],
                'last_error' => $message['last_error'],
            ];
        }

        return $messages;
    }

    private function assertOwner(string $id, string $worker): void
    {
        $message = $this->messages[$id] ?? null;
        if ($message === null || $message['reserved_by'] !== $worker
            || $message['reserved_until'] === null || $message['reserved_until'] <= time()) {
            throw new QueueLeaseException('Queue message lease is no longer owned by worker: ' . $id);
        }
    }

    private static function addSeconds(int $now, int $seconds): int
    {
        return $seconds > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $seconds;
    }
}
