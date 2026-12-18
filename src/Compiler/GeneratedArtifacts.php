<?php

declare(strict_types=1);

namespace Stride\Compiler;

/**
 * Tracks the root-relative paths written by compile-time generators, so a
 * later build can treat those files as outputs (not sources) and can prune
 * outputs a generator no longer produces.
 *
 * The list is persisted under var/cache/stride/generated.json. It is an
 * internal build-state file; the compiler reads it before discovery, and the
 * CLI writes it after a successful build.
 *
 * @internal
 */
final class GeneratedArtifacts
{
    /**
     * @return list<string>
     */
    public static function load(string $root): array
    {
        $file = self::stateFile($root);
        if (!is_file($file)) {
            return [];
        }

        $contents = @file_get_contents($file);
        if ($contents === false) {
            return [];
        }

        $decoded = json_decode((string) $contents, true);
        if (!is_array($decoded) || !is_array($decoded['files'] ?? null)) {
            return [];
        }

        $paths = [];
        foreach ($decoded['files'] as $path) {
            if (is_string($path) && self::isSafePath($path) && !in_array($path, $paths, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     */
    public static function save(string $root, array $paths): bool
    {
        $directory = rtrim($root, '/') . '/var/cache/stride';
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            return false;
        }

        $unique = [];
        foreach ($paths as $path) {
            if (is_string($path) && self::isSafePath($path) && !isset($unique[$path])) {
                $unique[$path] = true;
            }
        }
        ksort($unique);

        try {
            $encoded = json_encode(['files' => array_keys($unique)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }

        return @file_put_contents($directory . '/generated.json', $encoded . "\n") !== false;
    }

    /**
     * Delete files from $previous that are not in $current.
     *
     * @param list<string> $previous
     * @param list<string> $current
     */
    public static function pruneObsolete(string $root, array $previous, array $current): void
    {
        $keep = array_fill_keys($current, true);
        $root = rtrim($root, '/');
        foreach ($previous as $path) {
            if (isset($keep[$path]) || !self::isSafePath($path)) {
                continue;
            }

            $file = $root . '/' . $path;
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
    }

    public static function isSafePath(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/') || str_contains($path, '\\')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private static function stateFile(string $root): string
    {
        return rtrim($root, '/') . '/var/cache/stride/generated.json';
    }
}
