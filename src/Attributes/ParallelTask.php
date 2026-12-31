<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

/**
 * Marks a concrete, stateless, worker-safe task class (`__invoke(mixed $payload): mixed`)
 * validated at compile time so payloads and dependencies safely cross thread or
 * process boundaries.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class ParallelTask {}
