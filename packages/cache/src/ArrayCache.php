<?php

declare(strict_types=1);

namespace Stride\Cache;

final class ArrayCache implements Cache
{
    /** @var array<string, array{value: mixed, expires: ?int}> */
    private array $entries = [];

    public function get(string $key, mixed $default = null): mixed
    {
        if (!array_key_exists($key, $this->entries)) {
            return $default;
        }

        $entry = $this->entries[$key];
        if ($entry['expires'] !== null && $entry['expires'] <= time()) {
            unset($this->entries[$key]);

            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $expires = self::expiration($ttl);
        if ($expires !== null && $expires <= time()) {
            unset($this->entries[$key]);

            return true;
        }

        $this->entries[$key] = [
            'value' => $value,
            'expires' => $expires,
        ];

        return true;
    }

    public function delete(string $key): bool
    {
        if (!array_key_exists($key, $this->entries)) {
            return false;
        }

        unset($this->entries[$key]);

        return true;
    }

    public function has(string $key): bool
    {
        if (!array_key_exists($key, $this->entries)) {
            return false;
        }

        $entry = $this->entries[$key];
        if ($entry['expires'] !== null && $entry['expires'] <= time()) {
            unset($this->entries[$key]);

            return false;
        }

        return true;
    }

    public function clear(): bool
    {
        $this->entries = [];

        return true;
    }

    private static function expiration(null|int|\DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }

        if ($ttl instanceof \DateInterval) {
            return (new \DateTimeImmutable())->add($ttl)->getTimestamp();
        }

        if ($ttl > PHP_INT_MAX - time()) {
            // time() + $ttl would overflow to float; clamp to the largest
            // possible timestamp (the entry then never expires).
            return PHP_INT_MAX;
        }

        return time() + $ttl;
    }
}
