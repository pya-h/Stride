<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/**
 * Belongs-to relation. The foreign-key column defaults to
 * `<property>_id` (snake_case property name plus `_id`).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ManyToOne
{
    /** @param class-string $target */
    public function __construct(
        public string $target,
        public ?string $column = null,
        public bool $nullable = false,
    ) {}
}
