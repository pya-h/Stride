<?php

declare(strict_types=1);

namespace Stride\Cache;

final class RedisCache implements Cache
{
    private readonly string $prefix;

    public function __construct(private readonly \Redis $client, string $prefix = 'stride:')
    {
        self::assertBlockingIoAllowed();
        $this->prefix = $prefix;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $name = $this->key($key);
        $value = $this->client->get($name);
        if ($value === false) {
            return $default;
        }

        $data = @unserialize((string) $value, ['allowed_classes' => false]);
        if (!is_array($data) || !array_key_exists('v', $data)) {
            return $default;
        }

        return $data['v'];
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        if (!self::isStorable($value)) {
            return false;
        }

        $name = $this->key($key);
        $seconds = self::ttlSeconds($ttl);
        if ($seconds !== null) {
            if ($seconds <= 0) {
                // SETEX rejects a 0 timeout; an expired TTL stores nothing.
                $this->client->del($name);

                return true;
            }

            if ($seconds > self::MAX_SETEX_TTL) {
                return (bool) $this->client->set($name, serialize(['v' => $value]));
            }

            return (bool) $this->client->setex($name, $seconds, serialize(['v' => $value]));
        }

        return (bool) $this->client->set($name, serialize(['v' => $value]));
    }

    public function delete(string $key): bool
    {
        return $this->client->del($this->key($key)) > 0;
    }

    public function has(string $key): bool
    {
        // phpredis exists() returns the key count (int), not a bool.
        return (bool) $this->client->exists($this->key($key));
    }

    public function clear(): bool
    {
        // Only entries owned by this cache (prefixed) are removed.
        $pattern = strtr($this->prefix, [
            '\\' => '\\\\',
            '*' => '\\*',
            '?' => '\\?',
            '[' => '\\[',
            ']' => '\\]',
        ]) . '*';
        $iterator = null;
        do {
            $keys = $this->client->scan($iterator, $pattern, 100);
            if ($keys === false) {
                return false;
            }
            if ($keys !== []) {
                $this->client->del($keys);
            }
        } while ($iterator > 0);

        return true;
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    private static function assertBlockingIoAllowed(): void
    {
        if (class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync()
            && get_class(\Stride\Async\Async::runtime()) === 'Stride\\AsyncFiber\\FiberRuntime') {
            throw new \RuntimeException(
                'RedisCache uses blocking phpredis and cannot run under FiberRuntime; install amphp/redis for the async-fiber adapter or select a non-Fiber runtime.',
            );
        }
    }

    private const MAX_DEPTH = 64;

    // redis SETEX rejects timeouts above signed 32-bit INT_MAX
    private const MAX_SETEX_TTL = 2_147_483_647;

    private static function isStorable(mixed $value, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isStorable($item, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return !is_object($value) && !is_resource($value);
    }

    private static function ttlSeconds(null|int|\DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }
        if ($ttl instanceof \DateInterval) {
            $now = new \DateTimeImmutable();

            return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
        }

        return $ttl;
    }
}
