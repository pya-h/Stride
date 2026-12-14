<?php

declare(strict_types=1);

namespace Example\Cache;

use Stride\Cache\Cache;

final class Counter
{
    public function __construct(private readonly Cache $cache)
    {
    }

    public function bump(string $key): int
    {
        $value = (int) ($this->cache->get($key, 0) ?? 0) + 1;
        $this->cache->set($key, $value);

        return $value;
    }
}
