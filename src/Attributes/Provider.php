<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Provider
{
    public function __construct(
        public bool $lazy = false,
        public string $scope = 'worker',
    ) {}
}
