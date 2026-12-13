<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

use Stride\Attributes\Module;

#[Module(
    controllers: [TaskController::class],
    providers: [
        TaskService::class,
        InMemoryTaskRepository::class,
        RequestContext::class,
    ],
    bindings: [TaskRepository::class => InMemoryTaskRepository::class],
)]
final class TasksModule
{
}
