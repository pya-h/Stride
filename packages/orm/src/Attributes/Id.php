<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/** Marks the primary-key property. Generated ids use the database identity. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Id
{
    public function __construct(public bool $generated = true) {}
}
