<?php

declare(strict_types=1);

namespace Stride\Config;

final class Env
{
    /** @var array<string, string>|null */
    private static ?array $file = null;

    private static ?string $loadedRoot = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        $value = self::read($key);
        if ($value === null) {
            return $default;
        }

        return self::parse($value);
    }

    /**
     * Starting directory for `.env` lookup. Real process variables always win.
     */
    public static function load(string $root): void
    {
        $root = rtrim($root, '/');
        if (self::$loadedRoot === $root) {
            return;
        }

        self::$loadedRoot = $root;
        self::$file = EnvFile::parse($root . '/.env');
    }

    private static function read(string $key): ?string
    {
        foreach ([$_ENV, $_SERVER] as $source) {
            if (array_key_exists($key, $source) && is_scalar($source[$key])) {
                return (string) $source[$key];
            }
        }

        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        self::$file ??= [];

        return self::$file[$key] ?? null;
    }

    private static function parse(string $value): mixed
    {
        return match (strtolower($value)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $value,
        };
    }
}
