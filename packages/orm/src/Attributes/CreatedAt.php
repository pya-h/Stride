<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/** Datetime column set automatically when a row is created. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class CreatedAt {}
