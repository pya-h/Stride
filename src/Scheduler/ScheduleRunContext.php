<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;

final readonly class ScheduleRunContext
{
    public function __construct(
        public string $scheduleId,
        public string $runId,
        public DateTimeImmutable $scheduledAt,
        public DateTimeImmutable $startedAt,
        public string $timezone,
        public int $attempt = 1,
    ) {}
}
