<?php

declare(strict_types=1);

namespace Stride\Queue\Attributes;

use Attribute;
use InvalidArgumentException;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Job
{
    /**
     * @param list<int> $backoff seconds before retries; the last value is reused
     */
    public function __construct(
        public int $tries = 1,
        public array $backoff = [],
        public string $queue = 'default',
    ) {
        if ($tries < 1) {
            throw new InvalidArgumentException('Job tries must be at least one.');
        }
        if ($queue === '' || strlen($queue) > 128 || preg_match('/^[A-Za-z0-9_.-]+$/', $queue) !== 1) {
            throw new InvalidArgumentException('Job queue must be 1-128 ASCII letters, digits, dots, underscores or hyphens.');
        }
        if (!array_is_list($backoff)) {
            throw new InvalidArgumentException('Job backoff must be a list of integer seconds.');
        }
        foreach ($backoff as $delay) {
            if (!is_int($delay) || $delay < 0) {
                throw new InvalidArgumentException('Job backoff values must be non-negative integer seconds.');
            }
        }
    }
}
