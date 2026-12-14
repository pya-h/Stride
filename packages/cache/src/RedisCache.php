<?php

declare(strict_types=1);

namespace Stride\Cache;

final class RedisCache implements Cache
{
    public function __construct(private readonly \Redis $client) {}

    public function get(string $key, mixed $default = null): mixed
    {
        if (!$this->client->exists($key)) {
            return $default;
        }

        return $this->client->get($key);
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        if ($ttl === null) {
            return $this->client->set($key, $value);
        }

        $seconds = max(0, self::expiration($ttl) - time());

        return $this->client->setex($key, $seconds, $value);
    }

    public function delete(string $key): bool
    {
        return $this->client->del($key) > 0;
    }

    public function has(string $key): bool
    {
        return $this->client->exists($key);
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
