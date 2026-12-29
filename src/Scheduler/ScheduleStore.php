<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;

interface ScheduleStore
{
    /**
     * Acquire a per-schedule lock and hold it until release(), including while
     * the handler runs. A false result means another worker currently owns it.
     */
    public function acquire(string $scheduleId): bool;

    public function release(string $scheduleId): void;

    /** @return list<ScheduleRunRecord> */
    public function due(DateTimeImmutable $now): array;

    /**
     * Claim a new occurrence or an eligible retry. A previously running row
     * is recoverable only after its per-schedule lock has been acquired.
     */
    public function claim(
        string $scheduleId,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
        int $maxRetries,
    ): ?ScheduleRunAttempt;

    public function complete(ScheduleRunAttempt $attempt, DateTimeImmutable $completedAt): void;

    public function fail(
        ScheduleRunAttempt $attempt,
        DateTimeImmutable $failedAt,
        string $error,
        ?DateTimeImmutable $retryAt,
    ): void;

    public function discard(ScheduleRunRecord $record, DateTimeImmutable $at, string $reason): void;

    public function pruneCompletedBefore(DateTimeImmutable $before): int;
}
