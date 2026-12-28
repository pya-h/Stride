<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

use Example\Tasks\Http\RequireToken;
use Stride\Attributes\Cache;
use Stride\Attributes\Controller;
use Stride\Attributes\Delete;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Patch;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;
use Stride\Attributes\Throws;
use Stride\Http\Urls;

#[Controller('/tasks')]
#[Middleware(RequireToken::class)]
final class TaskController
{
    public function __construct(
        private readonly TaskService $tasks,
        private readonly Urls $urls,
    ) {}

    #[Get]
    #[Cache(maxAge: 30)]
    public function index(?bool $done = null): array
    {
        return ['data' => $this->tasks->all($done)];
    }

    #[Get('/{id:int}')]
    #[Returns(200, TaskDto::class)]
    #[Throws(TaskNotFound::class, 404)]
    public function show(int $id): array
    {
        return $this->tasks->find($id);
    }

    #[Get('/{id:int}/link')]
    #[Throws(TaskNotFound::class, 404)]
    public function link(int $id, RequestContext $context): array
    {
        $this->tasks->find($id);

        return [
            'url' => $this->urls->to('tasks.show', ['id' => $id]),
            'requestId' => $context->requestId(),
        ];
    }

    #[Post]
    #[Returns(201, TaskDto::class)]
    public function create(CreateTaskDto $dto): array
    {
        return $this->tasks->create($dto);
    }

    #[Patch('/{id:int}')]
    #[Returns(200, TaskDto::class)]
    #[Throws(TaskNotFound::class, 404)]
    public function update(int $id, UpdateTaskDto $dto): array
    {
        return $this->tasks->update($id, $dto);
    }

    #[Delete('/{id:int}')]
    #[Returns(204)]
    #[Throws(TaskNotFound::class, 404)]
    public function destroy(int $id): null
    {
        $this->tasks->delete($id);

        return null;
    }
}
