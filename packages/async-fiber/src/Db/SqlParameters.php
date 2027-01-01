<?php

declare(strict_types=1);

namespace Stride\AsyncFiber\Db;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use Stringable;

final class SqlParameters
{
    private function __construct() {}

    /**
     * Converts PDO-style positional and named placeholders to the positional
     * placeholder format accepted by Amp SQL drivers.
     *
     * @param array<int|string, mixed> $params
     * @return array{string, list<mixed>}
     */
    public static function compile(string $sql, array $params, string $driver): array
    {
        $hasNamedParams = $params !== [] && !array_is_list($params);
        $namedValues = [];
        if ($hasNamedParams) {
            foreach ($params as $key => $value) {
                if (!is_string($key)) {
                    throw new InvalidArgumentException('SQL parameters must be either a list or an all-named map.');
                }
                $name = ltrim($key, ':');
                if ($name === '' || array_key_exists($name, $namedValues)) {
                    throw new InvalidArgumentException("Invalid or duplicate named SQL parameter [{$key}].");
                }
                $namedValues[$name] = $value;
            }
        }

        $output = '';
        $orderedValues = [];
        $usedNames = [];
        $placeholderStyle = null;
        $length = strlen($sql);
        for ($index = 0; $index < $length;) {
            $char = $sql[$index];

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $backslashEscapes = $driver === 'mysql';
                if ($driver === 'pgsql' && $quote === "'" && in_array($sql[$index - 1] ?? '', ['e', 'E'], true)) {
                    $prefix = $sql[$index - 2] ?? '';
                    $backslashEscapes = $prefix === '' || !preg_match('/[A-Za-z0-9_]/', $prefix);
                }
                $output .= $char;
                $index++;
                while ($index < $length) {
                    $current = $sql[$index++];
                    $output .= $current;
                    if ($backslashEscapes && $current === '\\' && $index < $length) {
                        $output .= $sql[$index++];
                    } elseif ($current === $quote) {
                        if ($index < $length && $sql[$index] === $quote) {
                            $output .= $sql[$index++];
                        } else {
                            break;
                        }
                    }
                }
                continue;
            }

            if ($char === '-' && ($sql[$index + 1] ?? '') === '-'
                && (($sql[$index + 2] ?? '') === '' || ctype_space($sql[$index + 2]) || ord($sql[$index + 2]) < 32)) {
                $end = strpos($sql, "\n", $index + 2);
                $end = $end === false ? $length : $end + 1;
                $output .= substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }
            if ($driver === 'mysql' && $char === '#') {
                $end = strpos($sql, "\n", $index + 1);
                $end = $end === false ? $length : $end + 1;
                $output .= substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }
            if ($char === '/' && ($sql[$index + 1] ?? '') === '*') {
                $end = $index + 2;
                $depth = 1;
                while ($end < $length && $depth > 0) {
                    if (($sql[$end] ?? '') === '/' && ($sql[$end + 1] ?? '') === '*') {
                        $depth++;
                        $end += 2;
                    } elseif (($sql[$end] ?? '') === '*' && ($sql[$end + 1] ?? '') === '/') {
                        $depth--;
                        $end += 2;
                    } else {
                        $end++;
                    }
                }
                $output .= substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }
            if ($driver === 'pgsql' && $char === '$'
                && preg_match('/\G\$[A-Za-z_][A-Za-z0-9_]*\$|\G\$\$/', $sql, $match, 0, $index) === 1) {
                $delimiter = $match[0];
                $end = strpos($sql, $delimiter, $index + strlen($delimiter));
                $end = $end === false ? $length : $end + strlen($delimiter);
                $output .= substr($sql, $index, $end - $index);
                $index = $end;
                continue;
            }

            if ($char === '?') {
                if ($placeholderStyle === 'named' || $hasNamedParams) {
                    throw new InvalidArgumentException('Cannot mix positional and named SQL parameters.');
                }
                $placeholderStyle = 'positional';
                if (!array_key_exists(count($orderedValues), $params)) {
                    throw new InvalidArgumentException('Not enough positional SQL parameters were provided.');
                }
                $orderedValues[] = self::normalize($params[count($orderedValues)]);
                $output .= '?';
                $index++;
                continue;
            }

            if ($char === ':' && ($sql[$index - 1] ?? '') !== ':' && ($sql[$index + 1] ?? '') !== ':' && ($sql[$index + 1] ?? '') !== '='
                && preg_match('/\G:([A-Za-z_][A-Za-z0-9_]*)/', $sql, $match, 0, $index) === 1) {
                if ($placeholderStyle === 'positional' || ($hasNamedParams === false && $params !== [])) {
                    throw new InvalidArgumentException('Cannot mix positional and named SQL parameters.');
                }
                $placeholderStyle = 'named';
                $name = $match[1];
                if (!array_key_exists($name, $namedValues)) {
                    throw new InvalidArgumentException("Missing named SQL parameter [{$name}].");
                }
                $orderedValues[] = self::normalize($namedValues[$name]);
                $usedNames[$name] = true;
                $output .= '?';
                $index += strlen($match[0]);
                continue;
            }

            $output .= $char;
            $index++;
        }

        if ($placeholderStyle === 'positional' && count($orderedValues) !== count($params)) {
            throw new InvalidArgumentException('More SQL parameters were provided than the query uses.');
        }
        if ($placeholderStyle === 'named' && count($usedNames) !== count($namedValues)) {
            throw new InvalidArgumentException('More SQL parameters were provided than the query uses.');
        }
        if ($placeholderStyle === null && $params !== []) {
            throw new InvalidArgumentException('SQL parameters were provided, but the query has no placeholders.');
        }

        return [$output, $orderedValues];
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        } elseif ($value instanceof DateTimeInterface) {
            $value = $value->format('Y-m-d H:i:s');
        } elseif ($value instanceof Stringable) {
            $value = (string) $value;
        } elseif (is_resource($value)) {
            $value = stream_get_contents($value);
            if ($value === false) {
                throw new InvalidArgumentException('Could not read a resource SQL parameter.');
            }
        }

        if (is_bool($value)) {
            return (int) $value;
        }
        if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        throw new InvalidArgumentException('SQL parameters must be scalar, null, enum, date/time, stringable, or readable resources.');
    }
}
