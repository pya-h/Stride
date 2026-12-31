<?php

declare(strict_types=1);

namespace Example\Async;

use PDO;
use Stride\Attributes\Provider;
use Stride\Config\Config;
use Stride\Db\Database;
use Stride\Db\DatabaseFactory;

/**
 * Option B database provider: delegates to Stride\Db\DatabaseFactory so the
 * exact same controller/service code runs on PdoDatabase (PHP-FPM / sync) and
 * PooledPdoDatabase (Swoole / OpenSwoole coroutine worker).
 */
#[Provider]
final class OptionBDatabase implements Database
{
    private readonly Database $inner;

    public function __construct(Config $config)
    {
        $this->inner = DatabaseFactory::create($config);
    }

    public function backingClass(): string
    {
        return $this->inner::class;
    }

    public function driverName(): string
    {
        return $this->inner->driverName();
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->inner->fetchOne($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->inner->fetchAll($sql, $params);
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->inner->execute($sql, $params);
    }

    public function insert(string $sql, array $params = []): string
    {
        return $this->inner->insert($sql, $params);
    }

    public function transaction(callable $work): mixed
    {
        return $this->inner->transaction($work);
    }

    public function connection(): PDO
    {
        return $this->inner->connection();
    }
}
