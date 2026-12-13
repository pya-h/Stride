<?php

declare(strict_types=1);

namespace Stride\Validation;

use BackedEnum;
use Throwable;

final class Enums
{
    /**
     * Accepts the enum case itself, its backing value, or a numeric string for int-backed enums.
     *
     * @template T of BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    public static function from(mixed $value, string $enum): ?BackedEnum
    {
        if ($value instanceof $enum) {
            return $value;
        }
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        try {
            $converted = $enum::tryFrom($value);
        } catch (Throwable) {
            $converted = null;
        }

        if ($converted === null && is_numeric((string) $value)) {
            try {
                $converted = $enum::tryFrom((int) $value);
            } catch (Throwable) {
                $converted = null;
            }
        }

        return $converted;
    }
}
