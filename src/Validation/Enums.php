<?php

declare(strict_types=1);

namespace Stride\Validation;

use BackedEnum;
use Throwable;

final class Enums
{
    /** @var array<class-string, string|null> */
    private static array $backingTypes = [];

    /**
     * Accepts the enum case itself or its backing value in the backing type.
     * Numeric strings are accepted only for int-backed enums, and only as plain integers.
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

        $backing = self::$backingTypes[$enum] ??= self::backingType($enum);
        $candidate = match ($backing) {
            'int' => is_int($value) ? $value : (is_string($value) ? Ints::parse($value) : null),
            'string' => is_string($value) ? $value : null,
            default => null,
        };
        if ($candidate === null) {
            return null;
        }

        try {
            return $enum::tryFrom($candidate);
        } catch (Throwable) {
            return null;
        }
    }

    /** @param class-string<BackedEnum> $enum */
    private static function backingType(string $enum): ?string
    {
        if (!enum_exists($enum) || !is_subclass_of($enum, BackedEnum::class)) {
            return null;
        }
        $cases = $enum::cases();

        return $cases === [] ? null : (is_int($cases[0]->value) ? 'int' : 'string');
    }
}
