<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class CommandHandler
{
    /**
     * @param class-string $command
     */
    public function __construct(public string $command) {}
}
