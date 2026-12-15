<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/**
 * Has-many relation. `mappedBy` names the ManyToOne property on the target
 * entity that owns the foreign key.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class OneToMany
{
    /** @param class-string $target */
    public function __construct(
        public string $target,
        public string $mappedBy,
    ) {}
}
