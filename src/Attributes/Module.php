<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Module
{
    /**
     * @param list<class-string> $imports
     * @param list<class-string> $controllers
     * @param list<class-string> $providers
     * @param array<class-string, class-string> $bindings
     * @param list<class-string> $exports
     */
    public function __construct(
        public array $imports = [],
        public array $controllers = [],
        public array $providers = [],
        public array $bindings = [],
        public array $exports = [],
    ) {}
}
