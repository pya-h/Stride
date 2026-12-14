<?php

declare(strict_types=1);

namespace Stride\Cache;

interface Cache
{
    /**
     * Fetch the cached value or the provided default.
     *
     * @param mixed $default
     */
    public function get(string $key, mixed $default = null): mixed;

    /**
     * Store a value with an optional TTL.
     *
     * @param null|int|\DateInterval $ttl
     */
    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool;

    public function delete(string $key): bool;

    public function has(string $key): bool;

    public function clear(): bool;
}
