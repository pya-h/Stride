<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

final class ArrayOutboxStore implements OutboxStore
{
    /** @var array<string, OutboxMessage> */
    private array $messages = [];

    /** @var array<string, int> */
    private array $leases = [];

    public function add(OutboxMessage $message): string
    {
        $id = $message->id ?? bin2hex(random_bytes(16));
        $this->messages[$id] = new OutboxMessage(
            eventClass: $message->eventClass,
            payload: $message->payload,
            headers: $message->headers,
            createdAt: $message->createdAt,
            availableAt: $message->availableAt,
            attempts: $message->attempts,
            id: $id,
        );

        return $id;
    }

    public function claim(string $owner, int $limit, int $leaseSeconds): array
    {
        if ($owner === '') {
            throw new \InvalidArgumentException('Outbox owner cannot be empty.');
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException('Outbox batch limit must be at least 1.');
        }
        if ($leaseSeconds < 1) {
            throw new \InvalidArgumentException('Outbox lease seconds must be at least 1.');
        }

        $now = time();
        $claimed = [];
        foreach ($this->messages as $id => $message) {
            if ($message->availableAt > $now || ($this->leases[$id] ?? 0) > $now) {
                continue;
            }
            $claimed[] = $message;
            $this->leases[$id] = $now + $leaseSeconds;
            if (count($claimed) >= $limit) {
                break;
            }
        }

        return $claimed;
    }

    public function acknowledge(string $id): void
    {
        unset($this->messages[$id], $this->leases[$id]);
    }

    public function retry(string $id, int $attempts, int $availableAt, string $error): void
    {
        $message = $this->messages[$id] ?? null;
        if ($message === null) {
            return;
        }
        unset($this->leases[$id]);
        $this->messages[$id] = new OutboxMessage(
            eventClass: $message->eventClass,
            payload: $message->payload,
            headers: $message->headers,
            createdAt: $message->createdAt,
            availableAt: $availableAt,
            attempts: $attempts,
            id: $id,
        );
    }

    public function fail(string $id, int $attempts, string $error): void
    {
        unset($this->messages[$id], $this->leases[$id]);
    }
}
