<?php

declare(strict_types=1);

namespace Stride\Scheduler;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class ScheduleExpression
{
    private function __construct(
        public string $kind,
        public int $intervalNanoseconds = 0,
        public ?int $year = null,
        public ?int $month = null,
        public ?int $day = null,
        public ?int $hour = null,
        public ?int $minute = null,
        public ?int $second = null,
    ) {}

    public static function parse(string $expression): self
    {
        if ($expression === '') {
            throw new InvalidArgumentException('schedule expression must not be empty');
        }
        if (str_contains($expression, '/') || str_contains($expression, ':')) {
            return self::parseCalendar($expression);
        }

        return self::parseDuration($expression);
    }

    public function matches(DateTimeImmutable $date): bool
    {
        if ($this->kind !== 'calendar') {
            throw new \LogicException('Only calendar expressions can match wall-clock dates.');
        }

        return ($this->year === null || (int) $date->format('Y') === $this->year)
            && ($this->month === null || (int) $date->format('n') === $this->month)
            && ($this->day === null || (int) $date->format('j') === $this->day)
            && ($this->hour === null || (int) $date->format('G') === $this->hour)
            && ($this->minute === null || (int) $date->format('i') === $this->minute)
            && ($this->second === null || (int) $date->format('s') === $this->second);
    }

    private static function parseDuration(string $expression): self
    {
        $units = [
            'w' => 7 * 24 * 60 * 60 * 1_000_000_000,
            'd' => 24 * 60 * 60 * 1_000_000_000,
            'h' => 60 * 60 * 1_000_000_000,
            'm' => 60 * 1_000_000_000,
            's' => 1_000_000_000,
            'ms' => 1_000_000,
        ];
        $order = ['w' => 0, 'd' => 1, 'h' => 2, 'm' => 3, 's' => 4, 'ms' => 5];
        $offset = 0;
        $lastOrder = -1;
        $nanoseconds = 0;
        $length = strlen($expression);

        while ($offset < $length) {
            if (preg_match('/\G(\d+)(ms|w|d|h|m|s)/', $expression, $matches, 0, $offset) !== 1) {
                throw new InvalidArgumentException('invalid duration syntax; use ordered integer components such as 1h2m or 500ms');
            }

            $digits = ltrim($matches[1], '0');
            $digits = $digits === '' ? '0' : $digits;
            $unit = $matches[2];
            $unitOrder = $order[$unit];
            if ($unitOrder <= $lastOrder) {
                throw new InvalidArgumentException('duration components must appear once in w,d,h,m,s,ms order');
            }
            $lastOrder = $unitOrder;

            $remaining = PHP_INT_MAX - $nanoseconds;
            $maximum = intdiv($remaining, $units[$unit]);
            $maximumDigits = (string) $maximum;
            if (strlen($digits) > strlen($maximumDigits)
                || (strlen($digits) === strlen($maximumDigits) && strcmp($digits, $maximumDigits) > 0)) {
                throw new InvalidArgumentException('duration exceeds the supported integer range');
            }
            $value = (int) $digits;
            $nanoseconds += $value * $units[$unit];
            $offset += strlen($matches[0]);
        }

        if ($nanoseconds === 0) {
            throw new InvalidArgumentException('duration must be greater than zero');
        }

        return new self('interval', intervalNanoseconds: $nanoseconds);
    }

    private static function parseCalendar(string $expression): self
    {
        if (str_contains($expression, '  ')) {
            throw new InvalidArgumentException('calendar expression fields must be separated by one space');
        }
        $parts = explode(' ', $expression);
        if (count($parts) > 2 || in_array('', $parts, true)) {
            throw new InvalidArgumentException('calendar expression must be HH:MM:SS, Y/M/D, or Y/M/D HH:MM:SS');
        }

        $date = null;
        $clock = null;
        foreach ($parts as $part) {
            if (str_contains($part, '/')) {
                if ($date !== null) {
                    throw new InvalidArgumentException('calendar expression contains more than one date');
                }
                $date = explode('/', $part);
            } elseif (str_contains($part, ':')) {
                if ($clock !== null) {
                    throw new InvalidArgumentException('calendar expression contains more than one clock');
                }
                $clock = explode(':', $part);
            } else {
                throw new InvalidArgumentException('calendar expression must be HH:MM:SS, Y/M/D, or Y/M/D HH:MM:SS');
            }
        }

        if ($date === null && $clock === null) {
            throw new InvalidArgumentException('calendar expression must include a date or clock');
        }

        $year = $month = $day = $hour = $minute = $second = null;
        if ($date !== null) {
            if (count($date) !== 3) {
                throw new InvalidArgumentException('calendar date must contain year/month/day');
            }
            $year = self::calendarField($date[0], 4, 4, 1, 9999, 'year');
            $month = self::calendarField($date[1], 1, 2, 1, 12, 'month');
            $day = self::calendarField($date[2], 1, 2, 1, 31, 'day');

            if ($month !== null && $day !== null) {
                $validationYear = $year ?? 2000;
                if (!checkdate($month, $day, $validationYear)) {
                    throw new InvalidArgumentException('calendar date does not exist');
                }
            }
        }
        if ($clock !== null) {
            if (count($clock) !== 3) {
                throw new InvalidArgumentException('calendar clock must contain hour:minute:second');
            }
            $hour = self::calendarField($clock[0], 1, 2, 0, 23, 'hour');
            $minute = self::calendarField($clock[1], 1, 2, 0, 59, 'minute');
            $second = self::calendarField($clock[2], 1, 2, 0, 59, 'second');
        }

        return new self('calendar', year: $year, month: $month, day: $day, hour: $hour, minute: $minute, second: $second);
    }

    private static function calendarField(string $value, int $minDigits, int $maxDigits, int $minimum, int $maximum, string $name): ?int
    {
        if ($value === '*') {
            return null;
        }
        if (strlen($value) < $minDigits || strlen($value) > $maxDigits || preg_match('/^[0-9]+$/D', $value) !== 1) {
            throw new InvalidArgumentException('calendar ' . $name . ' must be * or an integer from ' . $minimum . ' to ' . $maximum);
        }
        $number = (int) $value;
        if ($number < $minimum || $number > $maximum) {
            throw new InvalidArgumentException('calendar ' . $name . ' must be * or an integer from ' . $minimum . ' to ' . $maximum);
        }

        return $number;
    }
}
