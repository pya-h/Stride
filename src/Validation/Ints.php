<?php

declare(strict_types=1);

namespace Stride\Validation;

final class Ints
{
    /** Parses a decimal integer only when it fits in a PHP int; overflow is not clamped. */
    public static function parse(string $value): ?int
    {
        $negative = str_starts_with($value, '-');
        $raw = $negative ? substr($value, 1) : $value;
        if ($raw === '' || !ctype_digit($raw)) {
            return null;
        }

        $digits = ltrim($raw, '0');
        if ($digits === '') {
            return 0;
        }

        $limit = $negative ? '9223372036854775808' : '9223372036854775807';
        if (strlen($digits) > strlen($limit) || (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
            return null;
        }

        return (int) $value;
    }
}
