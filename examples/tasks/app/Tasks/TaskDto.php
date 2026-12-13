<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

/**
 * The JSON shape of a task in a single-task response.
 */
final readonly class TaskDto
{
    public function __construct(
        public int $id,
        public string $title,
        public bool $done,
        public Priority $priority,
    ) {}
}
