<?php

declare(strict_types=1);

namespace Example\Cache;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/counter')]
final class CounterController
{
    public function __construct(private readonly Counter $counter)
    {
    }

    #[Get('/{key}')]
    public function show(string $key): array
    {
        return ['count' => $this->counter->bump($key)];
    }
}
