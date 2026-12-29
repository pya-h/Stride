<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use Closure;

final readonly class ScheduleTask
{
    /** @param Closure(ScheduleRunContext): void $handler */
    public function __construct(
        public string $id,
        public string $expression,
        private Closure $handler,
    ) {
        if ($id === '' || $expression === '') {
            throw new \InvalidArgumentException('Scheduled task ID and expression must not be empty.');
        }
    }

    public function run(ScheduleRunContext $context): void
    {
        ($this->handler)($context);
    }
}
