<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

interface TaskRepository
{
    /** @return list<array<string, mixed>> */
    public function all(?bool $done): array;

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;

    /** @return array<string, mixed> */
    public function create(string $title, Priority $priority): array;

    /** @param array<string, mixed> $changes @return array<string, mixed>|null */
    public function update(int $id, array $changes): ?array;

    public function delete(int $id): bool;
}
