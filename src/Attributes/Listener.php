<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Listener
{
    /**
     * @param class-string $event
     */
    public function __construct(
        public string $event,
        public int $priority = 0,
    ) {}
}
