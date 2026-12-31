<?php

declare(strict_types=1);

namespace Stride\Compiler;

use Stride\Validation\Ints;

final class PathParser
{
    private const TYPES = ['int', 'uuid', 'slug', 'alpha', 'alnum', 'string'];

    /** @param string ...$parts */
    public static function join(string ...$parts): string
    {
        $path = '';
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '' || $part === '/') {
                continue;
            }
            $path .= '/' . trim($part, '/');
        }

        if ($path === '') {
            return '/';
        }

        return rtrim($path, '/');
    }

    public function parse(string $path, ?string &$error = null): ?ParsedPath
    {
        $path = self::normalize($path);
        if ($path === null) {
            $error = 'route path must start with "/" and must not contain whitespace';

            return null;
        }

        $segments = $path === '/' ? [] : explode('/', substr($path, 1));
        $shapeSegments = [];
        $params = [];
        $seenOptional = false;
        $lastIndex = count($segments) - 1;

        foreach ($segments as $index => $segment) {
            if ($segment === '') {
                $error = 'route path must not contain empty segments';

                return null;
            }

            if (!str_contains($segment, '{')) {
                if (str_contains($segment, '}')) {
                    $error = 'malformed route parameter: ' . $segment;

                    return null;
                }
                $shapeSegments[] = $segment;
                continue;
            }

            $match = [];
            if (preg_match('/^\{([A-Za-z_][A-Za-z0-9_]*)(?::([a-z]+))?(\([^)]*\))?(\?)?(?:=([^}]*))?\}\z/', $segment, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
                $error = 'malformed route parameter: ' . $segment;

                return null;
            }

            $name = $match[1];
            $type = $match[2] ?? 'string';
            $constraints = $match[3] ?? null;
            $optional = ($match[4] ?? null) === '?' || ($match[5] ?? null) !== null;
            $defaultText = $match[5] ?? null;

            if (!in_array($type, self::TYPES, true)) {
                $error = "unsupported route parameter type '{$type}' in '{$segment}'";

                return null;
            }

            if (isset($params[$name])) {
                $error = "duplicate route parameter '{$name}'";

                return null;
            }

            if ($optional && $index !== $lastIndex) {
                $error = "optional route parameter '{$name}' must be the final segment";

                return null;
            }

            if ($optional) {
                $seenOptional = true;
            } elseif ($seenOptional) {
                $error = 'only one optional route parameter is allowed and it must be final';

                return null;
            }

            $min = null;
            $max = null;
            if ($constraints !== null) {
                if ($type !== 'int') {
                    $error = "constraints are only supported on int parameters ('{$segment}')";

                    return null;
                }
                $seenConstraints = [];
                foreach (explode(',', trim($constraints, '()')) as $constraint) {
                    [$key, $value] = array_pad(explode('=', $constraint, 2), 2, null);
                    $key = trim((string) $key);
                    $value = trim((string) $value);
                    $parsed = Ints::parse($value);
                    if (($key !== 'min' && $key !== 'max') || $parsed === null) {
                        $error = "invalid constraint '{$constraint}' in '{$segment}'";

                        return null;
                    }
                    if (isset($seenConstraints[$key])) {
                        $error = "duplicate constraint '{$key}' in '{$segment}'";

                        return null;
                    }
                    $seenConstraints[$key] = true;
                    if ($key === 'min') {
                        $min = $parsed;
                    } else {
                        $max = $parsed;
                    }
                }
                if ($min !== null && $max !== null && $min > $max) {
                    $error = "min cannot be greater than max in '{$segment}'";

                    return null;
                }
            }

            if ($defaultText !== null) {
                if ($type === 'int') {
                    if (preg_match('/^-?\d+\z/', $defaultText) !== 1) {
                        $error = "default for int parameter '{$name}' must be an integer";

                        return null;
                    }
                    $default = Ints::parse($defaultText);
                    if ($default === null) {
                        $error = "default for int parameter '{$name}' is out of range";

                        return null;
                    }
                    if (($min !== null && $default < $min) || ($max !== null && $default > $max)) {
                        $error = "default for int parameter '{$name}' violates its constraints";

                        return null;
                    }
                } else {
                    $valid = match ($type) {
                        'uuid' => preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $defaultText) === 1,
                        'slug' => preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\z/', $defaultText) === 1,
                        'alpha' => preg_match('/^[a-zA-Z]+\z/', $defaultText) === 1,
                        'alnum' => preg_match('/^[a-zA-Z0-9]+\z/', $defaultText) === 1,
                        default => true,
                    };
                    if (!$valid) {
                        $error = "default for {$type} parameter '{$name}' must be a valid {$type}";

                        return null;
                    }
                    $default = $defaultText;
                }
            } else {
                $default = null;
            }

            $params[$name] = new RouteParam(
                name: $name,
                type: $type,
                optional: $optional,
                hasDefault: $defaultText !== null,
                default: $default,
                min: $min,
                max: $max,
            );
            $shapeSegments[] = '{}';
        }

        $shape = '/' . implode('/', $shapeSegments);
        if ($shape === '/') {
            $shape = '/';
        }

        return new ParsedPath($path, $shape, array_values($params));
    }

    public static function normalize(string $path): ?string
    {
        if ($path !== '' && preg_match('/\s/', $path) === 1) {
            return null;
        }
        if ($path !== '' && !str_starts_with($path, '/')) {
            return null;
        }
        if ($path === '' || $path === '/') {
            return '/';
        }

        $path = rtrim($path, '/');

        return $path === '' ? '/' : $path;
    }

    public static function parentShape(string $shape): string
    {
        $position = strrpos($shape, '/');
        if ($position === false || $position === 0) {
            return '/';
        }

        return substr($shape, 0, $position);
    }
}
