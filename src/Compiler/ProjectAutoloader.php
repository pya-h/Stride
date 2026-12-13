<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class ProjectAutoloader
{
    /** @var array<string, bool> */
    private static array $registered = [];

    /** @var array<string, string> */
    private array $prefixes = [];

    /** @param array<string, mixed> $config */
    public function __construct(private readonly string $root, private readonly array $config = [])
    {
        $this->readComposer();
        $namespace = $config['namespace'] ?? null;
        $paths = $config['paths'] ?? ['app'];
        if (is_string($namespace) && $namespace !== '') {
            $this->prefixes[rtrim($namespace, '\\') . '\\'] = $this->absolute((string) ($paths[0] ?? 'app'));
        }

        if ($this->prefixes === []) {
            $this->prefixes['App\\'] = $this->absolute('app');
        }
    }

    public function register(): void
    {
        $key = $this->root . '|' . implode('|', array_keys($this->prefixes)) . '|' . implode('|', $this->prefixes);
        if (isset(self::$registered[$key])) {
            return;
        }
        self::$registered[$key] = true;

        $prefixes = $this->prefixes;
        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        spl_autoload_register(static function (string $class) use ($prefixes): void {
            foreach ($prefixes as $prefix => $directory) {
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }
                $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;

                    return;
                }
            }
        });
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public function paths(array $config): array
    {
        $paths = $config['paths'] ?? ['app'];
        $absolute = [];
        foreach ((array) $paths as $path) {
            $absolute[] = $this->absolute((string) $path);
        }

        return $absolute;
    }

    public function absolute(string $path): string
    {
        if (str_starts_with($path, '/')) {
            return rtrim($path, '/');
        }

        return rtrim($this->root . '/' . $path, '/');
    }

    public function expectedFile(string $class): ?string
    {
        $prefixes = $this->prefixes;
        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($prefixes as $prefix => $directory) {
            if (!str_starts_with($class, $prefix)) {
                continue;
            }

            return $directory . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        }

        return null;
    }

    private function readComposer(): void
    {
        $file = $this->root . '/composer.json';
        if (!is_file($file)) {
            return;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data)) {
            return;
        }

        foreach (['autoload', 'autoload-dev'] as $section) {
            $map = $data[$section]['psr-4'] ?? [];
            if (!is_array($map)) {
                continue;
            }
            foreach ($map as $prefix => $directory) {
                if (!is_string($prefix) || !is_string($directory)) {
                    continue;
                }
                $this->prefixes[rtrim($prefix, '\\') . '\\'] = $this->absolute($directory);
            }
        }
    }
}
