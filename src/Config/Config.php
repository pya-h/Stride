<?php

declare(strict_types=1);

namespace Stride\Config;

use InvalidArgumentException;

final class Config
{
    /** @param array<string, mixed> $values */
    public function __construct(private readonly array $values) {}

    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->values;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return $default;
            }
            $value = $value[$key];
        }

        return $value;
    }

    public function string(string $path, ?string $default = null): string
    {
        return $this->typed($path, 'string', $default, static fn (mixed $v): bool => is_string($v));
    }

    public function int(string $path, ?int $default = null): int
    {
        return $this->typed($path, 'int', $default, static fn (mixed $v): bool => is_int($v));
    }

    public function float(string $path, ?float $default = null): float
    {
        return $this->typed($path, 'float', $default, static fn (mixed $v): bool => is_int($v) || is_float($v));
    }

    public function bool(string $path, ?bool $default = null): bool
    {
        return $this->typed($path, 'bool', $default, static fn (mixed $v): bool => is_bool($v));
    }

    /**
     * @param array<mixed>|null $default
     * @return array<mixed>
     */
    public function array(string $path, ?array $default = null): array
    {
        return $this->typed($path, 'array', $default, static fn (mixed $v): bool => is_array($v));
    }

    public function has(string $path): bool
    {
        $value = $this->values;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return false;
            }
            $value = $value[$key];
        }

        return true;
    }

    private function typed(string $path, string $type, mixed $default, callable $accepts): mixed
    {
        $value = $this->get($path, $default);
        if ($value === null) {
            throw new InvalidArgumentException("Missing required config value '{$path}'.");
        }
        if (!$accepts($value)) {
            throw new InvalidArgumentException("Config value '{$path}' must be of type {$type}.");
        }

        return $value;
    }
}
