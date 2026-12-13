<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class TypeName
{
    public static function short(string $type): string
    {
        $position = strrpos($type, '\\');

        return $position === false ? $type : substr($type, $position + 1);
    }

    public static function nullable(string $type): bool
    {
        return str_starts_with($type, '?') || str_contains($type, '|null');
    }

    public static function stripNullable(string $type): string
    {
        $type = ltrim($type, '?');

        return str_replace('|null', '', $type);
    }

    public static function isScalar(string $type): bool
    {
        return in_array($type, ['int', 'float', 'string', 'bool'], true);
    }

    public static function snake(string $class): string
    {
        $short = self::short($class);
        $snake = preg_replace('/(?<!^)[A-Z]/', '_$0', $short);

        return strtolower((string) $snake);
    }

    public static function property(string $class): string
    {
        return lcfirst(self::short($class));
    }
}
