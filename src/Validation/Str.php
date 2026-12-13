<?php

declare(strict_types=1);

namespace Stride\Validation;

final class Str
{
    /** @var (\Closure(string): int)|null */
    private static ?\Closure $lengthFunction = null;

    public static function length(string $value): int
    {
        if (self::$lengthFunction === null) {
            self::$lengthFunction = match (true) {
                function_exists('mb_strlen') => static fn (string $value): int => mb_strlen($value, 'UTF-8'),
                function_exists('iconv_strlen') => static fn (string $value): int => (int) iconv_strlen($value, 'UTF-8'),
                default => static fn (string $value): int => strlen($value),
            };
        }

        return (self::$lengthFunction)($value);
    }
}
