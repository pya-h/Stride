<?php

declare(strict_types=1);

namespace Stride\Async;

/**
 * Request/coroutine-local key-value store keyed by Async::currentId().
 * Lazily allocated so requests that never store context pay zero allocations.
 */
final class Context
{
    /** @var array<int, array<string, mixed>> */
    private static array $stores = [];

    private function __construct() {}

    public static function hasAny(): bool
    {
        return self::$stores !== [];
    }

    public static function set(string $key, mixed $value): void
    {
        $id = Async::currentId();
        self::$stores[$id][$key] = $value;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$stores === []) {
            return $default;
        }

        $id = Async::currentId();

        return self::$stores[$id][$key] ?? $default;
    }

    public static function has(string $key): bool
    {
        if (self::$stores === []) {
            return false;
        }

        $id = Async::currentId();

        return isset(self::$stores[$id]) && array_key_exists($key, self::$stores[$id]);
    }

    public static function forget(string $key): void
    {
        if (self::$stores === []) {
            return;
        }

        $id = Async::currentId();
        unset(self::$stores[$id][$key]);
        if (isset(self::$stores[$id]) && self::$stores[$id] === []) {
            unset(self::$stores[$id]);
        }
    }

    /** @return array<string, mixed> */
    public static function all(?int $id = null): array
    {
        if (self::$stores === []) {
            return [];
        }

        return self::$stores[$id ?? Async::currentId()] ?? [];
    }

    public static function clear(?int $id = null): void
    {
        if (self::$stores === []) {
            return;
        }

        unset(self::$stores[$id ?? Async::currentId()]);
    }

    public static function resetAll(): void
    {
        self::$stores = [];
    }
}
