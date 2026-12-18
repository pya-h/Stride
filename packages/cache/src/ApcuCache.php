<?php

declare(strict_types=1);

namespace Stride\Cache;

final class ApcuCache implements Cache
{
    private readonly string $prefix;

    public function __construct(string $prefix = 'stride:')
    {
        $this->prefix = $prefix;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (!function_exists('apcu_fetch')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        $success = null;
        $value = apcu_fetch($this->key($key), $success);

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

        $ttlSeconds = 0;
        if ($ttl !== null) {
            $ttlSeconds = self::ttlSeconds($ttl);
            if ($ttlSeconds <= 0) {
                // An already-expired TTL means "store nothing".
                apcu_delete($this->key($key));

                return true;
            }
        }

        return apcu_store($this->key($key), $value, $ttlSeconds);
    }

    public function delete(string $key): bool
    {
        if (!function_exists('apcu_delete')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        return apcu_delete($this->key($key));
    }

    public function has(string $key): bool
    {
        if (!function_exists('apcu_exists')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        return apcu_exists($this->key($key));
    }

    public function clear(): bool
    {
        if (!function_exists('apcu_clear_cache')) {
            throw new \RuntimeException('The apcu extension is not loaded.');
        }

        // apcu_clear_cache() has no pattern option: it clears the whole
        // APCu store. Keys are namespaced (see the constructor) so they do
        // not collide with entries owned by other components.
        return apcu_clear_cache();
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    private static function ttlSeconds(null|int|\DateInterval $ttl): int
    {
        if ($ttl === null) {
            return 0;
        }

        if ($ttl instanceof \DateInterval) {
            return (int) round(
                $ttl->d * 86400 + $ttl->h * 3600 + $ttl->i * 60 + $ttl->s + $ttl->f,
            );
        }

        return $ttl;
    }
}
