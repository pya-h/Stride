<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

final class TaskService
{
    public function __construct(private readonly TaskRepository $tasks) {}

    /** @return list<array<string, mixed>> */
    public function all(?bool $done = null): array
    {
        return $this->tasks->all($done);
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        return $this->tasks->find($id) ?? throw new TaskNotFound($id);
    }

    /** @return array<string, mixed> */
    public function create(CreateTaskDto $dto): array
    {
        return $this->tasks->create($dto->title, $dto->priority);
    }

    /** @return array<string, mixed> */
    public function update(int $id, UpdateTaskDto $dto): array
    {
        $changes = array_filter(
            ['done' => $dto->done, 'title' => $dto->title],
            static fn (mixed $value): bool => $value !== null,
        );

        return $this->tasks->update($id, $changes) ?? throw new TaskNotFound($id);
    }

    public function delete(int $id): void
    {
        if (!$this->tasks->delete($id)) {
            throw new TaskNotFound($id);
        }
    }
}
