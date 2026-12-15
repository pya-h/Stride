<?php

declare(strict_types=1);

namespace Stride\Cache;

final class RedisCache implements Cache
{
    public function __construct(private readonly \Redis $client) {}

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->client->get($key);
        if ($value === false && !$this->client->exists($key)) {
            return $default;
        }

        return $value;
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $expires = self::expiration($ttl);
        if ($expires === null) {
            return (bool) $this->client->set($key, $value);
        }

        $seconds = $expires - time();
        if ($seconds <= 0) {
            // SETEX rejects a 0 timeout; an expired TTL stores nothing.
            $this->client->del($key);

            return true;
        }

        return (bool) $this->client->setex($key, $seconds, $value);
    }

    public function delete(string $key): bool
    {
        return $this->client->del($key) > 0;
    }

    public function has(string $key): bool
    {
        // phpredis exists() returns the key count (int), not a bool.
        return (bool) $this->client->exists($key);
    }

    public function clear(): bool
    {
        return $this->client->flushDB();
    }

    private static function expiration(null|int|\DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }

        if ($ttl instanceof \DateInterval) {
            return (new \DateTimeImmutable())->add($ttl)->getTimestamp();
        }

        return time() + $ttl;
    }
}
