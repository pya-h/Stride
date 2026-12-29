<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;

final readonly class ScheduleRunRecord
{
    public function __construct(
        public string $scheduleId,
        public string $runId,
        public DateTimeImmutable $scheduledAt,
        public int $attempts,
    ) {
        if ($scheduleId === '' || $runId === '' || $attempts < 1) {
            throw new \InvalidArgumentException('Schedule run record requires an ID and a positive attempt count.');
        }
    }
}
