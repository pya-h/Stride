<?php

declare(strict_types=1);

namespace Stride\Rt;

// Symbol stub for PHPStan only (see scanFiles in phpstan.neon); the real class
// comes from the stride extension and this file is never loaded at runtime.
final class Server
{
    /**
     * @param callable(array<string, mixed>): mixed $handler
     * @param array<string, int> $options
     */
    public static function run(callable $handler, string $host, int $port, array $options): void {}

    public static function bind(string $host, int $port): int {}

    /**
     * @param callable(array<string, mixed>): mixed $handler
     * @param array<string, int> $options
     */
    public static function runWithFd(int $fd, callable $handler, array $options): void {}
}
