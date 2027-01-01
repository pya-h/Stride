<?php

declare(strict_types=1);

use Stride\Async\Async;
use Stride\AsyncFiber\FiberRuntime;
use Stride\Cache\CacheFactory;
use Stride\Config\Config;
use Stride\Db\DatabaseFactory;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('fiber database and Redis adapters match Stride contract behavior against live services', function (): void {
    $mysqlDsn = getenv('STRIDE_FIBER_MYSQL_DSN');
    $postgresDsn = getenv('STRIDE_FIBER_PGSQL_DSN');
    $redisHost = getenv('STRIDE_FIBER_REDIS_HOST');
    if (!class_exists(\Amp\Future::class)
        || !function_exists('Amp\\async')
        || (!is_string($mysqlDsn) && !is_string($postgresDsn) && !is_string($redisHost))) {
        return;
    }

    $runtime = new FiberRuntime();
    $previous = Async::runtime();
    Async::setRuntime($runtime);

    try {
        \Amp\async(static function () use ($runtime, $mysqlDsn, $postgresDsn, $redisHost): void {
            $runtime->runInScope(static function () use ($mysqlDsn, $postgresDsn, $redisHost): void {
                foreach ([
                    'mysql' => [$mysqlDsn, 'STRIDE_FIBER_MYSQL_USER', 'STRIDE_FIBER_MYSQL_PASSWORD'],
                    'pgsql' => [$postgresDsn, 'STRIDE_FIBER_PGSQL_USER', 'STRIDE_FIBER_PGSQL_PASSWORD'],
                ] as $driver => [$dsn, $userKey, $passwordKey]) {
                    if (!is_string($dsn) || $dsn === '') {
                        continue;
                    }
                    $poolClass = $driver === 'mysql'
                        ? \Amp\Mysql\MysqlConnectionPool::class
                        : \Amp\Postgres\PostgresConnectionPool::class;
                    if (!class_exists($poolClass)) {
                        continue;
                    }

                    $config = new Config([
                        'database' => [
                            'dsn' => $dsn,
                            'username' => getenv($userKey) ?: ($driver === 'pgsql' ? 'postgres' : 'root'),
                            'password' => getenv($passwordKey) ?: null,
                            'pool' => ['max' => 2],
                        ],
                    ]);
                    $database = DatabaseFactory::create($config);
                    $table = 'stride_fiber_' . bin2hex(random_bytes(5));
                    $autoIncrement = $driver === 'mysql'
                        ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY'
                        : 'BIGSERIAL PRIMARY KEY';
                    try {
                        $database->execute("CREATE TABLE {$table} (id {$autoIncrement}, value VARCHAR(255) NOT NULL)");
                        assertSame(1, $database->execute("INSERT INTO {$table} (value) VALUES (:value)", ['value' => 'first']));
                        $id = $database->insert("INSERT INTO {$table} (value) VALUES (?)", ['second']);
                        assertTrue(ctype_digit($id));
                        assertSame(
                            ['value' => 'first'],
                            $database->fetchOne("SELECT value FROM {$table} WHERE id = :id", ['id' => 1]),
                        );
                        assertSame(2, count($database->fetchAll("SELECT id, value FROM {$table}")));

                        assertThrows(\RuntimeException::class, static function () use ($database, $table): void {
                            $database->transaction(static function () use ($database, $table): void {
                                $database->insert("INSERT INTO {$table} (value) VALUES (?)", ['rolled back']);
                                throw new \RuntimeException('rollback verification');
                            });
                        });
                        assertSame(2, (int) ($database->fetchOne("SELECT COUNT(*) AS count FROM {$table}")['count'] ?? 0));
                        assertThrows(
                            \Stride\Db\DatabaseException::class,
                            static fn () => $database->connection(),
                        );
                    } finally {
                        $database->execute("DROP TABLE IF EXISTS {$table}");
                    }
                }

                if (is_string($redisHost) && class_exists(\Amp\Redis\RedisClient::class)) {
                    $prefix = 'stride-test-' . bin2hex(random_bytes(5)) . ':';
                    $config = new Config([
                        'cache' => [
                            'driver' => 'redis',
                            'host' => $redisHost,
                            'port' => (int) (getenv('STRIDE_FIBER_REDIS_PORT') ?: 6379),
                            'password' => getenv('STRIDE_FIBER_REDIS_PASSWORD') ?: null,
                            'database' => (int) (getenv('STRIDE_FIBER_REDIS_DATABASE') ?: 0),
                            'prefix' => $prefix,
                        ],
                    ]);
                    $cache = CacheFactory::create($config);
                    $cache->set('value', ['ok' => true]);
                    assertSame(['ok' => true], $cache->get('value'));
                    assertTrue($cache->has('value'));
                    assertTrue($cache->set('expired', 'soon gone', -1));
                    assertSame('default', $cache->get('expired', 'default'));
                    assertTrue($cache->clear());
                    assertSame('default', $cache->get('value', 'default'));
                }
            });
        })->await();
    } finally {
        Async::setRuntime($previous);
    }
});
