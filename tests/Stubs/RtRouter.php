<?php

declare(strict_types=1);

namespace Stride\Rt;

// Symbol stub for PHPStan only (see scanFiles in phpstan.neon); the real class
// comes from the stride extension and this file is never loaded at runtime.
final class Router
{
    public function load(string $routesJson): void {}

    /** @return array{route: int, params: array<string, string|null>}|null */
    public function match(string $method, string $path): ?array
    {
        return null;
    }

    /** @return list<string> */
    public function allowed(string $path): array
    {
        return [];
    }

    public static function version(): string
    {
        return '';
    }
}
