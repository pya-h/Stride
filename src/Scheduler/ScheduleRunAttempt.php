<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;

final readonly class ScheduleRunAttempt
{
    public function __construct(
        public string $scheduleId,
        public string $runId,
        public DateTimeImmutable $scheduledAt,
        public int $attempt,
    ) {
        if ($scheduleId === '' || $runId === '' || $attempt < 1) {
            throw new \InvalidArgumentException('Schedule run attempt requires an ID and a positive attempt number.');
        }
    }
}
