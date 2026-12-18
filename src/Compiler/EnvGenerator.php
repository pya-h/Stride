<?php

declare(strict_types=1);

namespace Stride\Compiler;

use InvalidArgumentException;

/**
 * Builds the nested schema of typed `.env` values and renders the generated
 * accessor source. Compile-time only: values are converted to literals here
 * so runtime reads need no parsing or reflection.
 *
 * @phpstan-type EnvLeaf array{type: string, value: string}
 */
final class EnvGenerator
{
    /** @var array<string, mixed> */
    private array $tree;

    /** @param array<string, mixed> $tree */
    private function __construct(array $tree)
    {
        $this->tree = $tree;
    }

    /**
     * @param array<string, string> $values parsed env name => raw value
     */
    public static function fromValues(array $values): self
    {
        $tree = [];
        $sources = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            $value = (string) $value;
            [$path, $type] = self::describe($key, $value);
            self::insert($tree, $path, $key, ['type' => $type, 'value' => $value], $sources);
        }
        self::sortTree($tree);

        return new self($tree);
    }

    /** @return array<string, mixed> */
    public function tree(): array
    {
        return $this->tree;
    }

    public static function detect(string $value): string
    {
        if (preg_match('/^[+-]?\d+$/', $value) === 1) {
            return 'int';
        }
        if (is_numeric($value)) {
            return 'float';
        }
        $lower = strtolower($value);
        if ($lower === 'true' || $lower === 'false') {
            return 'bool';
        }
        if (strtotime($value) !== false) {
            return 'date';
        }

        return 'string';
    }

    /**
     * @return array{0: list<string>, 1: string}
     */
    private static function describe(string $key, string $value): array
    {
        $segments = explode('__', $key);
        foreach ($segments as $segment) {
            if ($segment === '') {
                throw new InvalidArgumentException("env key '{$key}' has an empty segment");
            }
        }

        $first = (string) array_shift($segments);
        $forced = null;
        foreach (['INT_' => 'int', 'FLOAT_' => 'float', 'BOOL_' => 'bool', 'DATE_' => 'date'] as $prefix => $type) {
            if (str_starts_with($first, $prefix)) {
                $forced = $type;
                $first = substr($first, strlen($prefix));
                break;
            }
        }
        if ($first === '') {
            throw new InvalidArgumentException("env key '{$key}' has no name after its type prefix");
        }

        $path = [self::camelize($first, $key)];
        foreach ($segments as $segment) {
            $path[] = self::camelize($segment, $key);
        }

        return [$path, self::resolveType($key, $forced, $value)];
    }

    private static function camelize(string $segment, string $key): string
    {
        $parts = array_values(array_filter(
            explode('_', $segment),
            static fn (string $part): bool => $part !== '',
        ));
        if ($parts === []) {
            throw new InvalidArgumentException("env key '{$key}' maps to an empty PHP identifier");
        }

        $name = strtolower((string) array_shift($parts));
        foreach ($parts as $part) {
            $name .= ucfirst(strtolower($part));
        }
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException("env key '{$key}' maps to invalid PHP identifier '{$name}'");
        }

        return $name;
    }

    private static function resolveType(string $key, ?string $forced, string $value): string
    {
        $detected = self::detect($value);
        if ($forced === null) {
            return $detected;
        }

        $compatible = match ($forced) {
            'int' => $detected === 'int',
            'float' => $detected === 'float' || $detected === 'int',
            'bool' => $detected === 'bool',
            'date' => $detected === 'date',
            default => false,
        };
        if (!$compatible) {
            throw new InvalidArgumentException(
                "env key '{$key}' is forced to {$forced} but its value looks like {$detected}",
            );
        }

        return $forced;
    }

    /**
     * @param array<string, mixed> $children
     * @param list<string> $path
     * @param array{type: string, value: string} $leaf
     * @param array<string, string> $sources
     */
    private static function insert(
        array &$children,
        array $path,
        string $key,
        array $leaf,
        array &$sources,
        string $prefix = '',
    ): void {
        $name = (string) array_shift($path);
        $pathKey = $prefix === '' ? $name : $prefix . '.' . $name;
        $exists = array_key_exists($name, $children);
        $existing = $exists ? $children[$name] : null;

        if ($path === []) {
            if ($exists) {
                $other = $sources[$pathKey] ?? 'unknown';
                if (is_array($existing) && isset($existing['type'])) {
                    throw new InvalidArgumentException("env keys '{$other}' and '{$key}' both map to '{$pathKey}'");
                }
                throw new InvalidArgumentException(
                    "env keys '{$other}' and '{$key}' conflict: '{$pathKey}' is both a value and a group",
                );
            }
            $children[$name] = $leaf;
            $sources[$pathKey] = $key;

            return;
        }

        if ($exists) {
            if (!is_array($existing) || !isset($existing['children']) || !is_array($existing['children'])) {
                $other = $sources[$pathKey] ?? 'unknown';
                throw new InvalidArgumentException(
                    "env keys '{$other}' and '{$key}' conflict: '{$pathKey}' is both a value and a group",
                );
            }
            /** @var array<string, mixed> $nested */
            $nested = $existing['children'];
            self::insert($nested, $path, $key, $leaf, $sources, $pathKey);
            $children[$name] = ['children' => $nested];

            return;
        }

        $sources[$pathKey] = $key;
        $nested = [];
        self::insert($nested, $path, $key, $leaf, $sources, $pathKey);
        $children[$name] = ['children' => $nested];
    }

    /**
     * @param array<string, mixed> $children
     */
    private static function sortTree(array &$children): void
    {
        ksort($children);
        foreach ($children as &$node) {
            if (is_array($node) && isset($node['children']) && is_array($node['children'])) {
                self::sortTree($node['children']);
            }
        }
    }
}
