<?php

declare(strict_types=1);

namespace Stride\Cache;

final class ApcuCache implements Cache
{
    public function get(string $key, mixed $default = null): mixed
    {
        if (!function_exists('apcu_fetch')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        $success = null;
        $value = apcu_fetch($key, $success);

        if (!$success) {
            return $default;
        }

        return $value;
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        if (!function_exists('apcu_store')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        $ttlSeconds = null;
        if ($ttl !== null) {
            $expires = self::expiration($ttl);
            $ttlSeconds = max(0, $expires - time());
        }

        return apcu_store($key, $value, $ttlSeconds ?? 0);
    }

    public function delete(string $key): bool
    {
        if (!function_exists('apcu_delete')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        return apcu_delete($key);
    }

    public function has(string $key): bool
    {
        if (!function_exists('apcu_exists')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        return apcu_exists($key);
    }

    public function clear(): bool
    {
        if (!function_exists('apcu_clear')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        return apcu_clear();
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
