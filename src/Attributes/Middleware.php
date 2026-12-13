<?php

declare(strict_types=1);

namespace Stride\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class Middleware
{
    /** @var list<class-string> */
    public array $middleware;

    /** @param class-string ...$middleware */
    public function __construct(string ...$middleware)
    {
        $this->middleware = array_values($middleware);
    }
}
