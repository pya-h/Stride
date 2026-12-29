<?php

declare(strict_types=1);

namespace Stride\Events\Outbox;

interface OutboxStore
{
    public function add(OutboxMessage $message): string;

    /** @return list<OutboxMessage> */
    public function claim(string $owner, int $limit, int $leaseSeconds): array;

    public function acknowledge(string $id): void;

    public function retry(string $id, int $attempts, int $availableAt, string $error): void;

    public function fail(string $id, int $attempts, string $error): void;
}
