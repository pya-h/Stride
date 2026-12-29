<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class Discovery
{
    private const CACHE_SCHEMA = 2;

    /**
     * @param list<string> $paths absolute directories
     * @return list<DiscoveredClass>
     */
    public function scan(
        array $paths,
        ?string $cacheFile = null,
        ?string $compilerVersion = null,
        ?string $root = null,
    ): array {
        $found = [];
        $cache = $this->loadCache($cacheFile);
        $cacheValid = ($cache['schema'] ?? null) === self::CACHE_SCHEMA
            && ($cache['compiler'] ?? null) === $compilerVersion;
        $cachedFiles = $cacheValid && is_array($cache['files'] ?? null) ? $cache['files'] : [];
        $basePath = $this->basePath($cacheFile, $root);
        $nextFiles = [];
        foreach ($paths as $path) {
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                $filePath = $file->getPathname();
                $hash = @sha1_file($filePath);
                if ($hash === false) {
                    continue;
                }
                $cacheKey = $this->cacheKey($filePath, $basePath);
                $entry = $cachedFiles[$cacheKey] ?? null;
                if (is_array($entry)
                    && ($entry['hash'] ?? null) === $hash
                    && is_array($entry['classes'] ?? null)) {
                    $classes = [];
                    foreach ($entry['classes'] as $class) {
                        if (!is_array($class)
                            || !is_string($class['class'] ?? null)
                            || !is_string($class['kind'] ?? null)
                            || !is_int($class['line'] ?? null)) {
                            $classes = [];
                            break;
                        }
                        $classes[] = new DiscoveredClass(
                            $class['class'],
                            $filePath,
                            $class['line'],
                            $class['kind'],
                        );
                    }
                } else {
                    $classes = $this->classesInFile($filePath);
                }
                $nextFiles[$cacheKey] = [
                    'hash' => $hash,
                    'classes' => array_map(
                        static fn (DiscoveredClass $class): array => [
                            'class' => $class->class,
                            'line' => $class->line,
                            'kind' => $class->kind,
                        ],
                        $classes,
                    ),
                ];
                foreach ($classes as $class) {
                    $found[$class->class] = $class;
                }
            }
        }

        ksort($found);
        $this->saveCache($cacheFile, $compilerVersion, $nextFiles, $cacheValid ? $cachedFiles : null);

        return array_values($found);
    }

    private function basePath(?string $cacheFile, ?string $root): ?string
    {
        if ($root === null && $cacheFile !== null && basename(dirname($cacheFile)) === '.stride') {
            $root = dirname($cacheFile, 2);
        }
        if ($root === null) {
            return null;
        }
        $base = realpath($root);

        return rtrim(is_string($base) ? $base : $root, '/\\');
    }

    private function cacheKey(string $file, ?string $basePath): string
    {
        if ($basePath === null) {
            return $file;
        }
        $normalized = $file;
        $real = realpath($file);
        if (is_string($real)) {
            $normalized = $real;
        }
        $prefix = rtrim($basePath, '/\\') . DIRECTORY_SEPARATOR;
        if (str_starts_with($normalized, $prefix)) {
            return str_replace(DIRECTORY_SEPARATOR, '/', substr($normalized, strlen($prefix)));
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', $normalized);
    }

    /** @return array<string, mixed> */
    private function loadCache(?string $cacheFile): array
    {
        if ($cacheFile === null || !is_file($cacheFile)) {
            return [];
        }
        $raw = @file_get_contents($cacheFile);
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $files
     * @param array<string, mixed>|null $previousFiles
     */
    private function saveCache(
        ?string $cacheFile,
        ?string $compilerVersion,
        array $files,
        ?array $previousFiles,
    ): void {
        if ($cacheFile === null) {
            return;
        }
        ksort($files);
        if ($previousFiles !== null && $previousFiles === $files) {
            return;
        }

        $json = json_encode([
            'schema' => self::CACHE_SCHEMA,
            'compiler' => $compilerVersion,
            'files' => $files,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($json)) {
            return;
        }
        $json .= "\n";
        $existing = @file_get_contents($cacheFile);
        if ($existing === $json) {
            return;
        }

        $directory = dirname($cacheFile);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            return;
        }
        $temporary = @tempnam($directory, '.graph-');
        if ($temporary === false) {
            return;
        }
        if (@file_put_contents($temporary, $json) !== strlen($json)) {
            @unlink($temporary);

            return;
        }
        @chmod($temporary, 0666 & ~umask());
        if (!@rename($temporary, $cacheFile)) {
            @unlink($temporary);
        }
    }

    /** @return list<DiscoveredClass> */
    private function classesInFile(string $file): array
    {
        $source = @file_get_contents($file);
        if ($source === false) {
            return [];
        }

        $tokens = token_get_all($source);
        $namespace = '';
        $classes = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    $part = $tokens[$j];
                    if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $namespace .= $part[1];
                        continue;
                    }
                    if ($part === ';' || $part === '{') {
                        break;
                    }
                }
                continue;
            }

            if (!in_array($token[0], [T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT], true)) {
                continue;
            }

            $previous = $this->previousSignificant($tokens, $i);
            if ($previous === T_DOUBLE_COLON || $previous === T_NEW) {
                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            $nameIndex = $i + 1;
            while (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $next = $tokens[++$nameIndex] ?? null;
            }
            if (!is_array($next) || $next[0] !== T_STRING) {
                continue;
            }

            $kind = match ($token[0]) {
                T_CLASS => 'class',
                T_INTERFACE => 'interface',
                T_ENUM => 'enum',
                T_TRAIT => 'trait',
            };

            $classes[] = new DiscoveredClass(
                class: $namespace === '' ? $next[1] : $namespace . '\\' . $next[1],
                file: $file,
                line: $token[2],
                kind: $kind,
            );
        }

        return $classes;
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private function previousSignificant(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? $token[0] : null;
        }

        return null;
    }
}
