<?php

declare(strict_types=1);

namespace Stride\Compiler;

use InvalidArgumentException;
use Stride\Validation\Ints;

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

    public function classCode(string $namespace, string $source = '.env'): string
    {
        $namespace = self::normalizeNamespace($namespace);
        $classes = self::classNames($this->tree);
        $blocks = self::classBlocks($this->tree, '', $classes);

        $lines = ['<?php', '', 'declare(strict_types=1);', '', self::header($source), ''];
        if ($namespace !== '') {
            $lines[] = 'namespace ' . $namespace . ';';
            $lines[] = '';
        }
        $lines[] = implode("\n\n", $blocks);

        return implode("\n", $lines) . "\n";
    }

    public function arrayCode(string $source = '.env'): string
    {
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            self::header($source),
            '',
            'return ' . self::exportArray($this->tree, 0) . ';',
        ];

        return implode("\n", $lines) . "\n";
    }

    public static function detect(string $value): string
    {
        if (preg_match('/^[+-]?\d+\z/', $value) === 1) {
            $normalized = str_starts_with($value, '+') ? substr($value, 1) : $value;
            if (Ints::parse($normalized) !== null) {
                return 'int';
            }

            return 'string';
        }
        if (is_numeric($value) && is_finite((float) $value)) {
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

        if (!$exists) {
            foreach (array_keys($children) as $sibling) {
                $sibling = (string) $sibling;
                if (strcasecmp($sibling, $name) === 0) {
                    $otherPath = $prefix === '' ? $sibling : $prefix . '.' . $sibling;
                    $other = $sources[$otherPath] ?? 'unknown';
                    throw new InvalidArgumentException(
                        "env keys '{$other}' and '{$key}' conflict: names '{$sibling}' and '{$name}' differ only by case",
                    );
                }
            }
        }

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

    private static function header(string $source): string
    {
        $source = str_replace(["\r", "\n"], ' ', $source);

        return '// Generated by stride env:gen from ' . $source . ' — do not edit.';
    }

    private static function normalizeNamespace(string $namespace): string
    {
        $namespace = trim($namespace, '\\');
        if ($namespace === '') {
            return '';
        }
        foreach (explode('\\', $namespace) as $segment) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $segment) !== 1) {
                throw new InvalidArgumentException("invalid namespace '{$namespace}'");
            }
        }

        return $namespace;
    }

    /**
     * @param array<string, mixed> $children
     * @return array<string, string>
     */
    private static function classNames(array $children): array
    {
        $classes = ['' => 'Env'];
        $used = ['env' => true];
        self::assignClassNames($children, '', $classes, $used);

        return $classes;
    }

    /**
     * @param array<string, mixed> $children
     * @param array<string, string> $classes
     * @param array<string, true> $used
     */
    private static function assignClassNames(array $children, string $prefix, array &$classes, array &$used): void
    {
        foreach ($children as $name => $node) {
            if (!is_array($node) || !isset($node['children']) || !is_array($node['children'])) {
                continue;
            }
            $path = $prefix === '' ? (string) $name : $prefix . '.' . $name;
            $base = 'Env';
            foreach (explode('.', $path) as $segment) {
                $base .= ucfirst($segment);
            }
            $className = $base;
            $suffix = 2;
            while (isset($used[strtolower($className)])) {
                $className = $base . $suffix;
                $suffix++;
            }
            $used[strtolower($className)] = true;
            $classes[$path] = $className;
            self::assignClassNames($node['children'], $path, $classes, $used);
        }
    }

    /**
     * @param array<string, mixed> $children
     * @param array<string, string> $classes
     * @return list<string>
     */
    private static function classBlocks(array $children, string $prefix, array $classes): array
    {
        $className = $classes[$prefix] ?? 'Env';
        $methods = [];
        foreach ($children as $name => $node) {
            if (!is_array($node)) {
                continue;
            }
            $path = $prefix === '' ? (string) $name : $prefix . '.' . $name;
            if (isset($node['type']) && is_string($node['type']) && isset($node['value']) && is_string($node['value'])) {
                $returnType = match ($node['type']) {
                    'int', 'float', 'bool', 'string' => $node['type'],
                    'date' => '\\DateTimeImmutable',
                    default => 'string',
                };
                $methods[] = implode("\n", [
                    '    public static function ' . $name . '(): ' . $returnType,
                    '    {',
                    '        return ' . self::literal($node['type'], $node['value']) . ';',
                    '    }',
                ]);
            } elseif (isset($node['children']) && is_array($node['children'])) {
                $nested = $classes[$path] ?? 'Env';
                $methods[] = implode("\n", [
                    '    public static function ' . $name . '(): ' . $nested,
                    '    {',
                    '        return new ' . $nested . '();',
                    '    }',
                ]);
            }
        }

        $lines = ['final class ' . $className, '{'];
        foreach ($methods as $index => $method) {
            if ($index > 0) {
                $lines[] = '';
            }
            $lines[] = $method;
        }
        $lines[] = '}';
        $blocks = [implode("\n", $lines)];

        foreach ($children as $name => $node) {
            if (is_array($node) && isset($node['children']) && is_array($node['children'])) {
                $path = $prefix === '' ? (string) $name : $prefix . '.' . $name;
                $blocks = array_merge($blocks, self::classBlocks($node['children'], $path, $classes));
            }
        }

        return $blocks;
    }

    private static function literal(string $type, string $value): string
    {
        return match ($type) {
            'int' => var_export((int) $value, true),
            'float' => var_export((float) $value, true),
            'bool' => strtolower($value) === 'true' ? 'true' : 'false',
            'date' => 'new \\DateTimeImmutable(' . var_export($value, true) . ')',
            default => var_export($value, true),
        };
    }

    /**
     * @param array<string, mixed> $children
     */
    private static function exportArray(array $children, int $depth): string
    {
        if ($children === []) {
            return '[]';
        }
        $indent = str_repeat('    ', $depth);
        $inner = str_repeat('    ', $depth + 1);
        $lines = ['['];
        foreach ($children as $name => $node) {
            $lines[] = $inner . var_export((string) $name, true) . ' => ' . self::exportArrayNode($node, $depth + 1) . ',';
        }
        $lines[] = $indent . ']';

        return implode("\n", $lines);
    }

    private static function exportArrayNode(mixed $node, int $depth): string
    {
        if (!is_array($node)) {
            return 'null';
        }
        if (isset($node['type']) && is_string($node['type']) && isset($node['value']) && is_string($node['value'])) {
            $type = $node['type'] === 'date' ? 'string' : $node['type'];

            return self::literal($type, $node['value']);
        }
        if (isset($node['children']) && is_array($node['children'])) {
            /** @var array<string, mixed> $children */
            $children = $node['children'];

            return self::exportArray($children, $depth);
        }

        return 'null';
    }
}
