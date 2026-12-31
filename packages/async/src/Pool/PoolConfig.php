<?php

declare(strict_types=1);

namespace Stride\Async\Pool;

use InvalidArgumentException;
use Stride\Config\Config;

final readonly class PoolConfig
{
    public const DEFAULT_MIN = 0;
    public const DEFAULT_MAX = 16;
    public const DEFAULT_BORROW_TIMEOUT_MS = 5_000;
    public const DEFAULT_IDLE_TIMEOUT_SECONDS = 60.0;
    public const DEFAULT_MAX_LIFETIME_SECONDS = 1_800.0;

    public function __construct(
        public int $min = self::DEFAULT_MIN,
        public int $max = self::DEFAULT_MAX,
        public int $borrowTimeoutMs = self::DEFAULT_BORROW_TIMEOUT_MS,
        public float $idleTimeoutSeconds = self::DEFAULT_IDLE_TIMEOUT_SECONDS,
        public float $maxLifetimeSeconds = self::DEFAULT_MAX_LIFETIME_SECONDS,
    ) {
        if ($min < 0) {
            throw new InvalidArgumentException('Pool min size must be zero or greater.');
        }
        if ($max < 1) {
            throw new InvalidArgumentException('Pool max size must be at least 1.');
        }
        if ($min > $max) {
            throw new InvalidArgumentException('Pool min size cannot exceed max size.');
        }
        if ($borrowTimeoutMs < 0) {
            throw new InvalidArgumentException('Pool borrow timeout must be zero or greater.');
        }
        if ($idleTimeoutSeconds < 0.0) {
            throw new InvalidArgumentException('Pool idle timeout must be zero or greater.');
        }
        if ($maxLifetimeSeconds < 0.0) {
            throw new InvalidArgumentException('Pool max lifetime must be zero or greater.');
        }
    }

    public static function fromConfig(Config $config, string $prefix = 'async.pool'): self
    {
        $int = static function (string $key, int $default) use ($config): int {
            $value = $config->get($key, $default);

            return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
        };
        $float = static function (string $key, float $default) use ($config): float {
            $value = $config->get($key, $default);

            return is_int($value) || is_float($value) ? (float) $value : (is_numeric($value) ? (float) $value : $default);
        };

        return new self(
            min: $int($prefix . '.min', self::DEFAULT_MIN),
            max: $int($prefix . '.max', self::DEFAULT_MAX),
            borrowTimeoutMs: $int($prefix . '.borrow_timeout_ms', self::DEFAULT_BORROW_TIMEOUT_MS),
            idleTimeoutSeconds: $float($prefix . '.idle_timeout_seconds', self::DEFAULT_IDLE_TIMEOUT_SECONDS),
            maxLifetimeSeconds: $float($prefix . '.max_lifetime_seconds', self::DEFAULT_MAX_LIFETIME_SECONDS),
        );
    }
}
