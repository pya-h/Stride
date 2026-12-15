<?php

declare(strict_types=1);

namespace Stride\Orm\Attributes;

use Attribute;

/**
 * Maps a property to a column. The column type is derived from the PHP
 * property type unless `type` is given (integer, bigint, string, text,
 * boolean, float, decimal, datetime, date, json, binary).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class Column
{
    public function __construct(
        public ?string $name = null,
        public ?string $type = null,
        public ?int $length = null,
        public ?int $precision = null,
        public ?int $scale = null,
        public bool $nullable = false,
        public bool $unique = false,
        public mixed $default = null,
        public bool $hasDefault = false,
    ) {}
}
