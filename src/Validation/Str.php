<?php

declare(strict_types=1);

namespace Stride\Validation;

final class Str
{
    private static ?string $lengthFunction = null;

    public static function length(string $value): int
    {
        if (self::$lengthFunction === null) {
            self::$lengthFunction = match (true) {
                function_exists('mb_strlen') => 'mb_strlen',
                function_exists('iconv_strlen') => 'iconv_strlen',
                default => 'strlen',
            };
        }

        return self::$lengthFunction === 'strlen'
            ? strlen($value)
            : (int) (self::$lengthFunction)($value, 'UTF-8');
    }
}
