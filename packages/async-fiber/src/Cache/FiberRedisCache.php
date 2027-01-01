<?php

declare(strict_types=1);

namespace Stride\AsyncFiber\Cache;

use Amp\Redis\Command\Option\SetOptions;
use Amp\Redis\RedisClient;
use Amp\Redis\RedisConfig;
use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Stride\Cache\Cache;
use Stride\Config\Config;

final class FiberRedisCache implements Cache
{
    private const MAX_DEPTH = 64;

    public function __construct(
        private readonly RedisClient $client,
        private readonly string $prefix = 'stride:',
    ) {}

    public static function fromConfig(Config $config): self
    {
        if (!class_exists(RedisClient::class) || !class_exists(RedisConfig::class)) {
            throw new \RuntimeException('The amphp/redis package is required for Fiber Redis connections.');
        }

        $host = $config->string('cache.host', '127.0.0.1');
        $port = $config->int('cache.port', 6379);
        $password = $config->get('cache.password');
        $database = $config->get('cache.database', 0);
        if ($host === '' || $port < 1 || $port > 65_535) {
            throw new InvalidArgumentException('Fiber Redis requires a non-empty cache.host and a cache.port between 1 and 65535.');
        }
        if ($password !== null && !is_string($password)) {
            throw new InvalidArgumentException('cache.password must be a string or null.');
        }
        if (!is_int($database) || $database < 0) {
            throw new InvalidArgumentException('cache.database must be a non-negative integer.');
        }

        $address = str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host;
        $redisConfig = RedisConfig::fromUri("tcp://{$address}:{$port}")
            ->withTimeout(2.0)
            ->withDatabase($database);
        if (is_string($password) && $password !== '') {
            $redisConfig = $redisConfig->withPassword($password);
        }

        return new self(self::createClient($redisConfig), $config->string('cache.prefix', 'stride:'));
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->client->get($this->key($key));
        if ($value === null) {
            return $default;
        }

        $data = @unserialize($value, ['allowed_classes' => false]);
        if (!is_array($data) || !array_key_exists('v', $data)) {
            return $default;
        }

        return $data['v'];
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        if (!self::isStorable($value)) {
            return false;
        }

        $seconds = self::ttlSeconds($ttl);
        if ($seconds !== null && $seconds <= 0) {
            $this->client->delete($this->key($key));

            return true;
        }

        $options = $seconds === null ? null : (new SetOptions())->withTtl($seconds);

        return $this->client->set($this->key($key), serialize(['v' => $value]), $options);
    }

    public function delete(string $key): bool
    {
        return $this->client->delete($this->key($key)) > 0;
    }

    public function has(string $key): bool
    {
        return $this->client->has($this->key($key));
    }

    public function clear(): bool
    {
        $pattern = strtr($this->prefix, [
            '\\' => '\\\\',
            '*' => '\\*',
            '?' => '\\?',
            '[' => '\\[',
            ']' => '\\]',
        ]) . '*';

        $keys = [];
        foreach ($this->client->scan($pattern, 100) as $key) {
            $keys[] = $key;
            if (count($keys) === 100) {
                $this->client->delete(array_shift($keys), ...$keys);
                $keys = [];
            }
        }
        if ($keys !== []) {
            $this->client->delete(array_shift($keys), ...$keys);
        }

        return true;
    }

    private function key(string $key): string
    {
        return $this->prefix . $key;
    }

    private static function isStorable(mixed $value, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        if (!is_array($value)) {
            return !is_object($value) && !is_resource($value);
        }
        foreach ($value as $item) {
            if (!self::isStorable($item, $depth + 1)) {
                return false;
            }
        }

        return true;
    }

    private static function ttlSeconds(null|int|DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }
        if ($ttl instanceof DateInterval) {
            $now = new DateTimeImmutable();

            return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
        }

        return $ttl;
    }

    private static function createClient(RedisConfig $config): RedisClient
    {
        return \Amp\Redis\createRedisClient($config);
    }
}
