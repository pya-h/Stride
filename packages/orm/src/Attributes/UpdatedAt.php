<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/** Datetime column refreshed automatically on every save. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class UpdatedAt {}
