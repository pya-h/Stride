<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class Scheduler
{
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
     */
    public function run(array $tasks, DateTimeZone $timezone, \Closure $shouldContinue): void
    {
        if ($tasks === []) {
            throw new \InvalidArgumentException('Scheduler requires at least one compiled task.');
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
                if ($expression->intervalNanoseconds > PHP_INT_MAX - $nowMonotonic) {
                    throw new \InvalidArgumentException('Schedule interval is too large for the monotonic timer: ' . $task->id);
                }
                $nextMonotonic = $nowMonotonic + $expression->intervalNanoseconds;
                if (!is_int($nextMonotonic)) {
                    throw new \InvalidArgumentException('Schedule interval is too large for the monotonic timer: ' . $task->id);
                }
                $nextWall = self::addNanoseconds($nowWall, $expression->intervalNanoseconds, $timezone);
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

                $startedAt = new DateTimeImmutable('now', $timezone);
                $context = new ScheduleRunContext(
                    scheduleId: $id,
                    runId: bin2hex(random_bytes(16)),
                    scheduledAt: $scheduledAt,
                    startedAt: $startedAt,
                    timezone: $timezone->getName(),
                );
                echo 'schedule started: ' . $id . ' run=' . $context->runId . "\n";
                try {
                    $task->run($context);
                    echo 'schedule completed: ' . $id . ' run=' . $context->runId . "\n";
                } catch (Throwable $error) {
                    fwrite(STDERR, 'schedule failed: ' . $id . ' run=' . $context->runId . ' '
                        . $error::class . ': ' . $error->getMessage() . "\n");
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
            $this->sleepUntilNext($states, $timezone, $hasCalendar);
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
    private function sleepUntilNext(array $states, DateTimeZone $timezone, bool $hasCalendar): void
    {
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
}
