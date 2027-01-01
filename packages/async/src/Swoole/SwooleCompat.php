<?php

declare(strict_types=1);

namespace Stride\Async\Swoole;

use RuntimeException;

/**
 * Thin compatibility shim over ext-swoole (`Swoole\*`) and ext-openswoole
 * (`OpenSwoole\*`) so the rest of stride/async handles both flavors identically.
 */
final class SwooleCompat
{
    private const FLAVOR_SWOOLE = 'swoole';
    private const FLAVOR_OPENSWOOLE = 'openswoole';

    private function __construct() {}

    public static function flavor(): ?string
    {
        if (extension_loaded(self::FLAVOR_SWOOLE) && class_exists('Swoole\\Coroutine', false)) {
            return self::FLAVOR_SWOOLE;
        }
        if (extension_loaded(self::FLAVOR_OPENSWOOLE) && class_exists('OpenSwoole\\Coroutine', false)) {
            return self::FLAVOR_OPENSWOOLE;
        }

        return null;
    }

    public static function isLoaded(): bool
    {
        return self::flavor() !== null;
    }

    public static function namespacePrefix(): string
    {
        return match (self::flavor()) {
            self::FLAVOR_SWOOLE => 'Swoole\\',
            self::FLAVOR_OPENSWOOLE => 'OpenSwoole\\',
            default => throw new RuntimeException('Neither ext-swoole nor ext-openswoole is loaded.'),
        };
    }

    public static function hookAllFlag(): int
    {
        if (defined('SWOOLE_HOOK_ALL')) {
            return (int) constant('SWOOLE_HOOK_ALL');
        }
        if (defined('OpenSwoole\\Runtime::HOOK_ALL')) {
            return (int) constant('OpenSwoole\\Runtime::HOOK_ALL');
        }

        return 0;
    }

    public static function enableHooks(): void
    {
        $runtimeClass = self::namespacePrefix() . 'Runtime';
        if (!class_exists($runtimeClass, false) || !method_exists($runtimeClass, 'enableCoroutine')) {
            return;
        }

        $hookAll = self::hookAllFlag();
        // Swoole 6 dropped the leading bool; older Swoole/OpenSwoole require it
        $parameters = (new \ReflectionMethod($runtimeClass, 'enableCoroutine'))->getNumberOfParameters();
        if ($parameters <= 1) {
            if ($hookAll !== 0) {
                $runtimeClass::enableCoroutine($hookAll);
            } else {
                $runtimeClass::enableCoroutine();
            }

            return;
        }

        if ($hookAll !== 0) {
            $runtimeClass::enableCoroutine(true, $hookAll);
        } else {
            $runtimeClass::enableCoroutine(true);
        }
    }

    public static function coroutineId(): int
    {
        if (!self::isLoaded()) {
            return 0;
        }

        $coroutineClass = self::namespacePrefix() . 'Coroutine';
        $cid = $coroutineClass::getCid();

        return is_int($cid) && $cid > 0 ? $cid : 0;
    }

    public static function inCoroutine(): bool
    {
        return self::coroutineId() > 0;
    }

    public static function defer(callable $callback): void
    {
        $coroutineClass = self::namespacePrefix() . 'Coroutine';
        $coroutineClass::defer($callback);
    }

    public static function sleep(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        $coroutineClass = self::namespacePrefix() . 'Coroutine';
        $coroutineClass::sleep($seconds);
    }

    public static function createCoroutine(callable $task): int|false
    {
        $coroutineClass = self::namespacePrefix() . 'Coroutine';
        /** @var int|false $cid */
        $cid = $coroutineClass::create($task);

        return $cid;
    }

    /** @return class-string */
    public static function channelClass(): string
    {
        /** @var class-string */
        return self::namespacePrefix() . 'Coroutine\\Channel';
    }

    /** @return class-string */
    public static function httpServerClass(): string
    {
        /** @var class-string */
        return self::namespacePrefix() . 'Http\\Server';
    }

    public static function isChannelTimeout(object $channel): bool
    {
        $errCode = $channel->errCode ?? 0;
        if (defined('SWOOLE_CHANNEL_TIMEOUT')) {
            return $errCode === constant('SWOOLE_CHANNEL_TIMEOUT');
        }

        return $errCode === -1;
    }
}
