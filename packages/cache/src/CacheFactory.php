<?php

declare(strict_types=1);

namespace Stride\Cache;

use Stride\Config\Config;

final class CacheFactory
{
    public static function create(Config $config): Cache
    {
        $driver = (string) ($config->get('cache.driver') ?? 'array');

        switch ($driver) {
            case 'array':
                return new ArrayCache();
            case 'file':
                $directory = $config->string('cache.directory', sys_get_temp_dir() . '/stride-cache');

                return new FileCache($directory);
            case 'apcu':
                if (!extension_loaded('apcu')) {
                    throw new \RuntimeException('The apcu extension is required for the apcu cache driver.');
                }

                return new ApcuCache($config->string('cache.prefix', 'stride:'));
            case 'redis':
                if (class_exists(\Stride\Async\Async::class, false)
                    && \Stride\Async\Async::isAsync()
                    && get_class(\Stride\Async\Async::runtime()) === 'Stride\\AsyncFiber\\FiberRuntime') {
                    if (class_exists('Stride\\AsyncFiber\\Cache\\FiberRedisCache')) {
                        return \Stride\AsyncFiber\Cache\FiberRedisCache::fromConfig($config);
                    }

                    throw new \RuntimeException(
                        'Fiber runtime cannot use blocking Redis I/O. Install the async-fiber Redis adapter or select a non-Fiber runtime.',
                    );
                }
                if (!extension_loaded('redis') || !class_exists('\Redis')) {
                    throw new \RuntimeException('The redis extension is required for the redis cache driver.');
                }

                $poolEnabled = $config->get('cache.pool.enabled', true) !== false;
                if ($poolEnabled
                    && class_exists(\Stride\Async\Async::class, false)
                    && \Stride\Async\Async::isAsync()
                    && class_exists('Stride\\Async\\Cache\\PooledRedisCache')) {
                    return \Stride\Async\Cache\PooledRedisCache::fromConfig($config);
                }

                return new RedisCache(self::redisClient($config), $config->string('cache.prefix', 'stride:'));
            default:
                throw new \InvalidArgumentException("Unknown cache driver: {$driver}");
        }
    }

    private static function redisClient(Config $config): \Redis
    {
        $host = $config->string('cache.host', '127.0.0.1');
        $port = $config->int('cache.port', 6379);

        $client = new \Redis();
        if (!$client->connect($host, $port, 2.0)) {
            throw new \RuntimeException("Cannot connect to Redis at {$host}:{$port}");
        }
        $password = $config->get('cache.password');
        if (is_string($password) && $password !== '') {
            if (!$client->auth($password)) {
                throw new \RuntimeException('Redis authentication failed.');
            }
        }
        $database = $config->get('cache.database');
        if (is_int($database) && $database > 0) {
            if (!$client->select($database)) {
                throw new \RuntimeException("Cannot select Redis database {$database}.");
            }
        }

        return $client;
    }
}
