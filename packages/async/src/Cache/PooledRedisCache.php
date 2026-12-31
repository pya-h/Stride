<?php

declare(strict_types=1);

namespace Stride\Async\Cache;

use DateInterval;
use Redis;
use RuntimeException;
use Stride\Async\Pool\ConnectionPool;
use Stride\Async\Pool\PoolConfig;
use Stride\Cache\Cache;
use Stride\Cache\RedisCache;
use Stride\Config\Config;
use Throwable;

/**
 * Option B pooled Redis Cache backed by ConnectionPool<\Redis> so concurrent
 * coroutines never multiplex commands over one shared Redis socket.
 */
final class PooledRedisCache implements Cache
{
    private const CONNECT_TIMEOUT_SECONDS = 2.0;

    /** @var ConnectionPool<Redis> */
    private readonly ConnectionPool $pool;

    /** @var \WeakMap<Redis, RedisCache> */
    private \WeakMap $wrappers;

    /**
     * @param callable(): Redis $connector
     */
    public function __construct(
        callable $connector,
        private readonly string $prefix = 'stride:',
        ?PoolConfig $poolConfig = null,
    ) {
        $this->wrappers = new \WeakMap();
        $this->pool = new ConnectionPool(
            $poolConfig ?? new PoolConfig(),
            $connector,
            healthCheck: static function (Redis $redis): bool {
                try {
                    return $redis->isConnected();
                } catch (Throwable) {
                    return false;
                }
            },
            destructor: static function (Redis $redis): void {
                try {
                    $redis->close();
                } catch (Throwable) {
                    // ignore close errors on evicted sockets
                }
            },
        );
    }

    public static function fromConfig(Config $config): self
    {
        $host = $config->string('cache.host', '127.0.0.1');
        $port = $config->int('cache.port', 6379);
        $password = $config->get('cache.password');
        $database = $config->get('cache.database');
        $prefix = $config->string('cache.prefix', 'stride:');
        $poolConfig = PoolConfig::fromConfig($config, 'cache.pool');

        $connector = static function () use ($host, $port, $password, $database): Redis {
            $client = new Redis();
            if (!$client->connect($host, $port, self::CONNECT_TIMEOUT_SECONDS)) {
                throw new RuntimeException("Cannot connect to Redis at {$host}:{$port}");
            }
            if (is_string($password) && $password !== '' && !$client->auth($password)) {
                throw new RuntimeException('Redis authentication failed.');
            }
            if (is_int($database) && $database > 0 && !$client->select($database)) {
                throw new RuntimeException("Cannot select Redis database {$database}.");
            }

            return $client;
        };

        return new self($connector, $prefix, $poolConfig);
    }

    public function warm(): void
    {
        $this->pool->warm();
    }

    public function close(): void
    {
        $this->pool->close();
    }

    /** @return array{active: int, idle: int, waiters: int, created: int, discarded: int, max: int} */
    public function poolStats(): array
    {
        return $this->pool->stats();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->pool->withConnection(
            fn (Redis $redis): mixed => $this->wrapper($redis)->get($key, $default),
            discardOnError: true,
        );
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        return $this->pool->withConnection(
            fn (Redis $redis): bool => $this->wrapper($redis)->set($key, $value, $ttl),
            discardOnError: true,
        );
    }

    public function delete(string $key): bool
    {
        return $this->pool->withConnection(
            fn (Redis $redis): bool => $this->wrapper($redis)->delete($key),
            discardOnError: true,
        );
    }

    public function has(string $key): bool
    {
        return $this->pool->withConnection(
            fn (Redis $redis): bool => $this->wrapper($redis)->has($key),
            discardOnError: true,
        );
    }

    public function clear(): bool
    {
        return $this->pool->withConnection(
            fn (Redis $redis): bool => $this->wrapper($redis)->clear(),
            discardOnError: true,
        );
    }

    private function wrapper(Redis $redis): RedisCache
    {
        return $this->wrappers[$redis] ??= new RedisCache($redis, $this->prefix);
    }
}
