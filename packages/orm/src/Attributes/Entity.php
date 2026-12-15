<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/**
 * Marks a plain PHP class as an ORM entity. Without an explicit table the
 * name is derived from the class name (snake_case, pluralized): User -> users.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Entity
{
    public function __construct(public ?string $table = null) {}
}
