<?php

declare(strict_types=1);

namespace Stride\Server;

use InvalidArgumentException;
use RuntimeException;

/**
 * Resolves the HTTP server runtime for `Application::serve()` / `stride serve`.
 */
final class ServerRuntimes
{
    public const VALID_NAMES = ['auto', 'native', 'swoole', 'fiber'];

    private const SWOOLE_RUNTIME_CLASS = 'Stride\\Async\\Swoole\\SwooleServerRuntime';
    private const FIBER_RUNTIME_CLASS = 'Stride\\AsyncFiber\\FiberServerRuntime';

    private function __construct() {}

    public static function resolve(string $requested = 'auto'): ServerRuntime
    {
        $requested = strtolower(trim($requested));
        if ($requested === '') {
            $requested = 'auto';
        }

        if (!in_array($requested, self::VALID_NAMES, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unknown server runtime "%s" (expected one of: %s).',
                $requested,
                implode(', ', self::VALID_NAMES),
            ));
        }

        return match ($requested) {
            'native' => self::requireAvailable(
                new NativeServerRuntime(),
                'Worker mode needs the native stride extension; build it under ext/ and load it with '
                . '-d extension=..., or use FPM / php -S instead (see ext/README.md).',
            ),
            'swoole' => self::requireSwoole(),
            'fiber' => self::requireFiber(),
            default => self::resolveAuto(),
        };
    }

    private static function resolveAuto(): ServerRuntime
    {
        $swoole = self::instantiateOptional(self::SWOOLE_RUNTIME_CLASS);
        if ($swoole !== null && $swoole->isAvailable()) {
            return $swoole;
        }

        $native = new NativeServerRuntime();
        if ($native->isAvailable()) {
            return $native;
        }

        $fiber = self::instantiateOptional(self::FIBER_RUNTIME_CLASS);
        if ($fiber !== null && $fiber->isAvailable()) {
            return $fiber;
        }

        throw new RuntimeException(
            'Worker mode needs the native stride extension, stride/async (Swoole/OpenSwoole), or '
            . 'stride/async-fiber (Amp/Revolt); build ext/ and load it with -d extension=..., install an optional '
            . 'runtime package, or use FPM / php -S instead.',
        );
    }

    private static function requireSwoole(): ServerRuntime
    {
        $runtime = self::instantiateOptional(self::SWOOLE_RUNTIME_CLASS);
        if ($runtime === null || !$runtime->isAvailable()) {
            throw new RuntimeException(
                'Server runtime "swoole" requires stride/async with ext-swoole or ext-openswoole loaded.',
            );
        }

        return $runtime;
    }

    private static function requireFiber(): ServerRuntime
    {
        $runtime = self::instantiateOptional(self::FIBER_RUNTIME_CLASS);
        if ($runtime === null || !$runtime->isAvailable()) {
            throw new RuntimeException(
                'Server runtime "fiber" requires stride/async-fiber (revolt/event-loop + amphp/http-server).',
            );
        }

        return $runtime;
    }

    private static function requireAvailable(ServerRuntime $runtime, string $message): ServerRuntime
    {
        if (!$runtime->isAvailable()) {
            throw new RuntimeException($message);
        }

        return $runtime;
    }

    private static function instantiateOptional(string $class): ?ServerRuntime
    {
        if (!class_exists($class)) {
            return null;
        }

        $instance = new $class();

        return $instance instanceof ServerRuntime ? $instance : null;
    }
}
