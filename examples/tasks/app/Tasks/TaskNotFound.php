<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

use Stride\Http\HttpException;

final class TaskNotFound extends HttpException
{
    public function __construct(int $id)
    {
        parent::__construct(404, 'Task ' . $id . ' was not found.', 'task_not_found');
    }
}
