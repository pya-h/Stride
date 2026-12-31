<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Scheduler
{
    private const MAX_ERROR_BYTES = 4096;

    public static function timezone(string $name): DateTimeZone
    {
        if ($name !== 'UTC' && !in_array($name, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new \InvalidArgumentException('Scheduler timezone must be a named timezone identifier, such as UTC or Europe/Paris.');
        }

        return new DateTimeZone($name);
    }

    /**
     * Run compiled tasks serially. A slow task blocks this process; missed
     * interval ticks are skipped rather than queued for an unbounded catch-up.
     *
     * @param list<ScheduleTask> $tasks
     * @param \Closure(): bool $shouldContinue
     * @param list<int> $backoffSeconds
     */
    public function run(
        array $tasks,
        DateTimeZone $timezone,
        \Closure $shouldContinue,
        ?ScheduleStore $store = null,
        int $maxRetries = 0,
        array $backoffSeconds = [5, 30, 300],
    ): void {
        if ($tasks === []) {
            throw new \InvalidArgumentException('Scheduler requires at least one compiled task.');
        }
        if ($maxRetries < 0 || $maxRetries > 100) {
            throw new \InvalidArgumentException('Scheduler retry count must be between 0 and 100.');
        }
        if ($store === null && $maxRetries > 0) {
            throw new \InvalidArgumentException('Scheduler retries require a persistent schedule store.');
        }
        if (!array_is_list($backoffSeconds)) {
            throw new \InvalidArgumentException('Scheduler retry backoff must be a list.');
        }
        foreach ($backoffSeconds as $delay) {
            if (!is_int($delay) || $delay < 0) {
                throw new \InvalidArgumentException('Scheduler retry backoff values must be non-negative integers.');
            }
        }
        $states = [];
        $nowMonotonic = hrtime(true);
        $nowWall = new DateTimeImmutable('now', $timezone);
        $hasCalendar = false;
        foreach ($tasks as $task) {
            if (isset($states[$task->id])) {
                throw new \InvalidArgumentException('Duplicate scheduled task ID: ' . $task->id);
            }
            $expression = ScheduleExpression::parse($task->expression);
            $nextMonotonic = null;
            $nextWall = null;
            if ($expression->kind === 'interval') {
                $firstDelay = $expression->intervalNanoseconds;
                if ($store !== null) {
                    $epochNanoseconds = ((int) $nowWall->format('U') * 1_000_000_000)
                        + ((int) $nowWall->format('u') * 1_000);
                    $firstDelay -= $epochNanoseconds % $expression->intervalNanoseconds;
                    if ($firstDelay === 0) {
                        $firstDelay = $expression->intervalNanoseconds;
                    }
                }
                if ($firstDelay > PHP_INT_MAX - $nowMonotonic) {
                    throw new \InvalidArgumentException('Schedule interval is too large for the monotonic timer: ' . $task->id);
                }
                $nextMonotonic = $nowMonotonic + $firstDelay;
                if (!is_int($nextMonotonic)) {
                    throw new \InvalidArgumentException('Schedule interval is too large for the monotonic timer: ' . $task->id);
                }
                $nextWall = self::addNanoseconds($nowWall, $firstDelay, $timezone);
            } else {
                $hasCalendar = true;
            }
            $states[$task->id] = [
                'task' => $task,
                'expression' => $expression,
                'next_monotonic' => $nextMonotonic,
                'next_wall' => $nextWall,
                'last_calendar_second' => $expression->kind === 'calendar' ? $nowWall->getTimestamp() : null,
            ];
        }

        while (true) {
            if (!$this->continueRunning($shouldContinue)) {
                return;
            }
            if ($store !== null) {
                $this->runStoredDueTasks(
                    $store,
                    $states,
                    new DateTimeImmutable('now', $timezone),
                    $timezone,
                    $maxRetries,
                    $backoffSeconds,
                    $shouldContinue,
                );
            }
            foreach ($states as $id => &$state) {
                if (!$this->continueRunning($shouldContinue)) {
                    break;
                }
                $task = $state['task'];
                $expression = $state['expression'];
                $scheduledAt = null;
                if ($expression->kind === 'interval') {
                    $currentMonotonic = hrtime(true);
                    if ($state['next_monotonic'] === null || $currentMonotonic < $state['next_monotonic']) {
                        continue;
                    }
                    $scheduledAt = $state['next_wall'];
                    if (!$scheduledAt instanceof DateTimeImmutable) {
                        throw new \LogicException('Invalid interval wall-clock state for ' . $id);
                    }
                } else {
                    $currentWall = new DateTimeImmutable('now', $timezone);
                    $currentSecond = $currentWall->getTimestamp();
                    if (!$expression->matches($currentWall)
                        || $state['last_calendar_second'] === $currentSecond) {
                        continue;
                    }
                    $state['last_calendar_second'] = $currentSecond;
                    $scheduledAt = $currentWall->setTime(
                        (int) $currentWall->format('G'),
                        (int) $currentWall->format('i'),
                        (int) $currentWall->format('s'),
                    );
                }

                if ($store === null) {
                    $this->runWithoutStore($task, $scheduledAt, $timezone);
                } else {
                    $this->runStoredTask(
                        $store,
                        $task,
                        $scheduledAt,
                        new DateTimeImmutable('now', $timezone),
                        $timezone,
                        $maxRetries,
                        $backoffSeconds,
                    );
                }

                if ($expression->kind === 'interval') {
                    $finishedMonotonic = hrtime(true);
                    $dueMonotonic = $state['next_monotonic'];
                    $period = $expression->intervalNanoseconds;
                    if ($dueMonotonic === null || $period <= 0) {
                        throw new \LogicException('Invalid interval scheduler state for ' . $id);
                    }
                    $elapsed = $finishedMonotonic > $dueMonotonic ? $finishedMonotonic - $dueMonotonic : 0;
                    if (!is_int($elapsed)) {
                        throw new \RuntimeException('Schedule interval overflow while calculating elapsed time for ' . $id);
                    }
                    $steps = intdiv($elapsed, $period) + 1;
                    if ($steps > intdiv(PHP_INT_MAX - $dueMonotonic, $period)) {
                        throw new \RuntimeException('Schedule interval overflow for ' . $id);
                    }
                    $advance = $steps * $period;
                    $nextMonotonic = $dueMonotonic + $advance;
                    $nextWall = $state['next_wall'];
                    if (!$nextWall instanceof DateTimeImmutable) {
                        throw new \LogicException('Invalid interval wall-clock state for ' . $id);
                    }
                    $state['next_monotonic'] = $nextMonotonic;
                    $state['next_wall'] = self::addNanoseconds($nextWall, $advance, $timezone);
                }
            }
            unset($state);

            if (!$this->continueRunning($shouldContinue)) {
                return;
            }
            $this->sleepUntilNext($states, $timezone, $hasCalendar, $store !== null);
        }
    }

    /**
     * @param array<string, array{
     *     task: ScheduleTask,
     *     expression: ScheduleExpression,
     *     next_monotonic: int|null,
     *     next_wall: DateTimeImmutable|null,
     *     last_calendar_second: int|null
     * }> $states
     * @param list<int> $backoffSeconds
     */
    private function runStoredDueTasks(
        ScheduleStore $store,
        array $states,
        DateTimeImmutable $now,
        DateTimeZone $timezone,
        int $maxRetries,
        array $backoffSeconds,
        \Closure $shouldContinue,
    ): void {
        foreach ($store->due($now) as $record) {
            if (!$this->continueRunning($shouldContinue)) {
                return;
            }
            $state = $states[$record->scheduleId] ?? null;
            if (!is_array($state)) {
                if (!$store->acquire($record->scheduleId)) {
                    continue;
                }
                try {
                    $store->discard(
                        $record,
                        new DateTimeImmutable('now', $timezone),
                        'Scheduled method is not present in the compiled application.',
                    );
                    fwrite(STDERR, 'schedule discarded: ' . $record->scheduleId . ' run=' . $record->runId
                        . ' (not in compiled application)' . "\n");
                } finally {
                    $store->release($record->scheduleId);
                }

                continue;
            }
            $this->runStoredTask(
                $store,
                $state['task'],
                $record->scheduledAt,
                new DateTimeImmutable('now', $timezone),
                $timezone,
                $maxRetries,
                $backoffSeconds,
            );
        }
    }

    /** @param list<int> $backoffSeconds */
    private function runStoredTask(
        ScheduleStore $store,
        ScheduleTask $task,
        DateTimeImmutable $scheduledAt,
        DateTimeImmutable $now,
        DateTimeZone $timezone,
        int $maxRetries,
        array $backoffSeconds,
    ): void {
        if (!$store->acquire($task->id)) {
            return;
        }
        try {
            $attempt = $store->claim($task->id, $scheduledAt, $now, $maxRetries);
            if ($attempt === null) {
                return;
            }
            $startedAt = new DateTimeImmutable('now', $timezone);
            $context = new ScheduleRunContext(
                scheduleId: $task->id,
                runId: $attempt->runId,
                scheduledAt: $attempt->scheduledAt,
                startedAt: $startedAt,
                timezone: $timezone->getName(),
                attempt: $attempt->attempt,
            );
            echo 'schedule started: ' . $task->id . ' run=' . $context->runId . ' attempt=' . $attempt->attempt . "\n";
            try {
                $task->run($context);
            } catch (Throwable $error) {
                $failedAt = new DateTimeImmutable('now', $timezone);
                $retryAt = null;
                if ($attempt->attempt <= $maxRetries) {
                    $delaySeconds = $backoffSeconds === []
                        ? 0
                        : $backoffSeconds[min($attempt->attempt - 1, count($backoffSeconds) - 1)];
                    $retryAt = $failedAt->modify('+' . $delaySeconds . ' seconds');
                    if (!$retryAt instanceof DateTimeImmutable) {
                        throw new \RuntimeException('Unable to calculate scheduler retry time.');
                    }
                }
                $store->fail($attempt, $failedAt, self::errorMessage($error), $retryAt);
                $retryMessage = $retryAt === null ? '' : ' retry_at=' . $retryAt->format('c');
                fwrite(STDERR, 'schedule failed: ' . $task->id . ' run=' . $context->runId . ' attempt='
                    . $attempt->attempt . ' ' . $error::class . ': ' . $error->getMessage() . $retryMessage . "\n");

                return;
            }
            $store->complete($attempt, new DateTimeImmutable('now', $timezone));
            echo 'schedule completed: ' . $task->id . ' run=' . $context->runId . "\n";
        } finally {
            $store->release($task->id);
        }
    }

    private function runWithoutStore(
        ScheduleTask $task,
        DateTimeImmutable $scheduledAt,
        DateTimeZone $timezone,
    ): void {
        $context = new ScheduleRunContext(
            scheduleId: $task->id,
            runId: bin2hex(random_bytes(16)),
            scheduledAt: $scheduledAt,
            startedAt: new DateTimeImmutable('now', $timezone),
            timezone: $timezone->getName(),
        );
        echo 'schedule started: ' . $task->id . ' run=' . $context->runId . "\n";
        try {
            $task->run($context);
            echo 'schedule completed: ' . $task->id . ' run=' . $context->runId . "\n";
        } catch (Throwable $error) {
            fwrite(STDERR, 'schedule failed: ' . $task->id . ' run=' . $context->runId . ' '
                . $error::class . ': ' . $error->getMessage() . "\n");
        }
    }

    /**
     * @param array<string, array{
     *     task: ScheduleTask,
     *     expression: ScheduleExpression,
     *     next_monotonic: int|null,
     *     next_wall: DateTimeImmutable|null,
     *     last_calendar_second: int|null
     * }> $states
     */
    private function sleepUntilNext(
        array $states,
        DateTimeZone $timezone,
        bool $hasCalendar,
        bool $pollStoredRuns,
    ): void {
        $nowMonotonic = hrtime(true);
        $waitNanoseconds = $hasCalendar ? 1_000_000_000 : PHP_INT_MAX;
        foreach ($states as $state) {
            if ($state['next_monotonic'] !== null) {
                $waitNanoseconds = min($waitNanoseconds, max(0, $state['next_monotonic'] - $nowMonotonic));
            }
        }

        if ($hasCalendar) {
            $nowWall = new DateTimeImmutable('now', $timezone);
            $microseconds = (int) $nowWall->format('u');
            $untilSecond = (1_000_000 - $microseconds) * 1_000;
            $waitNanoseconds = min($waitNanoseconds, $untilSecond);
        }
        if ($pollStoredRuns) {
            $waitNanoseconds = min($waitNanoseconds, 1_000_000_000);
        }

        $seconds = intdiv($waitNanoseconds, 1_000_000_000);
        $nanoseconds = $waitNanoseconds % 1_000_000_000;
        if ($seconds > 0) {
            if (time_nanosleep($seconds, $nanoseconds) === false) {
                throw new \RuntimeException('Unable to sleep until the next scheduled task.');
            }

            return;
        }
        $waitMicroseconds = max(1, intdiv($waitNanoseconds + 999, 1_000));
        usleep($waitMicroseconds);
    }

    /** @phpstan-impure */
    private function continueRunning(\Closure $callback): bool
    {
        return $callback();
    }

    private static function addNanoseconds(DateTimeImmutable $date, int $nanoseconds, DateTimeZone $timezone): DateTimeImmutable
    {
        $totalMicroseconds = ((int) $date->format('U') * 1_000_000)
            + (int) $date->format('u')
            + intdiv($nanoseconds, 1_000);
        $seconds = intdiv($totalMicroseconds, 1_000_000);
        $microseconds = $totalMicroseconds % 1_000_000;
        if ($microseconds < 0) {
            $seconds--;
            $microseconds += 1_000_000;
        }
        $utc = DateTimeImmutable::createFromFormat(
            'U.u',
            $seconds . '.' . str_pad((string) $microseconds, 6, '0', STR_PAD_LEFT),
            new DateTimeZone('UTC'),
        );
        if (!$utc instanceof DateTimeImmutable) {
            throw new \RuntimeException('Unable to calculate the next scheduled wall-clock time.');
        }

        return $utc->setTimezone($timezone);
    }

    private static function errorMessage(Throwable $error): string
    {
        $message = $error::class . ': ' . $error->getMessage();
        if (strlen($message) <= self::MAX_ERROR_BYTES) {
            return $message;
        }
        if (function_exists('mb_strcut')) {
            return mb_strcut($message, 0, self::MAX_ERROR_BYTES, 'UTF-8');
        }

        $truncated = substr($message, 0, self::MAX_ERROR_BYTES);
        while ($truncated !== '' && (ord($truncated[-1]) & 0xC0) === 0x80) {
            $truncated = substr($truncated, 0, -1);
        }
        if ($truncated !== '' && (ord($truncated[-1]) & 0xC0) === 0xC0) {
            $truncated = substr($truncated, 0, -1);
        }

        return $truncated;
    }
}
