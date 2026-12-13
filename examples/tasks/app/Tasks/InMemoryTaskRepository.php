<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

final class InMemoryTaskRepository implements TaskRepository
{
    /** @var array<int, array<string, mixed>> */
    private array $tasks = [];

    private int $nextId = 1;

    public function __construct()
    {
        $this->create('Write the Stride examples', Priority::High);
        $this->create('Review the generated app', Priority::Medium);
        $this->create('Read the docs', Priority::Low);
    }

    public function all(?bool $done): array
    {
        return array_values(array_filter(
            $this->tasks,
            static fn (array $task): bool => $done === null || $task['done'] === $done,
        ));
    }

    public function find(int $id): ?array
    {
        return $this->tasks[$id] ?? null;
    }

    public function create(string $title, Priority $priority): array
    {
        $id = $this->nextId++;
        $this->tasks[$id] = [
            'id' => $id,
            'title' => $title,
            'done' => false,
            'priority' => $priority,
        ];

        return $this->tasks[$id];
    }

    public function update(int $id, array $changes): ?array
    {
        if (!isset($this->tasks[$id])) {
            return null;
        }

        foreach ($changes as $key => $value) {
            if (array_key_exists($key, $this->tasks[$id])) {
                $this->tasks[$id][$key] = $value;
            }
        }

        return $this->tasks[$id];
    }

    public function delete(int $id): bool
    {
        if (!isset($this->tasks[$id])) {
            return false;
        }
        unset($this->tasks[$id]);

        return true;
    }
}
