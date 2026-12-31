<?php

declare(strict_types=1);

namespace Stride\Db\Schema;

/** @internal SQL literal rendering for DEFAULT clauses. */
final class Literal
{
    public static function render(mixed $value, bool $nativeBooleans, bool $escapeBackslash = false): string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        }
        if ($value === null) {
            return 'NULL';
        }
        if (is_bool($value)) {
            return $nativeBooleans ? ($value ? 'TRUE' : 'FALSE') : ($value ? '1' : '0');
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new \InvalidArgumentException('Non-finite float cannot be a column default.');
            }

            return (string) $value;
        }
        if (is_string($value)) {
            if ($escapeBackslash) {
                $value = str_replace('\\', '\\\\', $value);
            }

            return "'" . str_replace("'", "''", $value) . "'";
        }

        throw new \InvalidArgumentException('Unsupported column default of type ' . get_debug_type($value) . '.');
    }

    public static function assertIdentifier(string $name, string $what = 'identifier'): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new \InvalidArgumentException("Invalid {$what} name: {$name}");
        }
    }
}
