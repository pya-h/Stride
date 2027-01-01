<?php

declare(strict_types=1);

// I/O-bound concurrency benchmark (M7).
//
//   php bench/async.php [--engines=fpm,native,swoole,fiber] [--scenarios=sim,db,redis]
//                       [--concurrency=1,16,64] [--latency-ms=50]
//                       [--duration=2s] [--warmup=500ms] [--runs=1]
//                       [--workers=4] [--pool-max=16] [--out=bench/results/<date>-async]
//
// Compiles a temporary Stride fixture app and serves it through PHP-FPM
// (nginx + php-fpm), the native sync worker (stride extension), the Swoole
// coroutine worker with PooledPdoDatabase, and the optional Fiber server with
// Amp protocol adapters. Each scenario injects the same
// per-request I/O latency:
//   sim   -> Async::sleep() (cooperative sleep on Swoole/Fiber, usleep on sync)
//   db    -> SELECT SLEEP() / pg_sleep() through Database (PooledPdoDatabase
//            on Swoole, PdoDatabase on FPM/native)
//   redis -> Redis BLPOP timeout (real Redis round-trip/blocking wait)
//
// The load generator uses curl_multi with keep-alive connections and reports
// request median/p50/p95/p99, error rate, throughput, and summed PSS from
// /proc/<pid>/smaps_rollup across the server process tree (not summed VmRSS).
// Requires BENCH_DB_DSN (+ optional BENCH_DB_USER / BENCH_DB_PASSWORD) for the
// db scenario; Redis defaults to 127.0.0.1:6379. Pooled DB connections are
// capped per worker, so workers * pool-max must stay below the database's
// max_connections (the benchmark checks this up front). The Fiber engine
// requires --workers=1 and Composer autoload containing Amp; set
// BENCH_FIBER_AUTOLOAD if it is not available at <repo>/vendor/autoload.php.

require dirname(__DIR__) . '/src/autoload.php';

const ASYNC_BENCH_ENGINES = ['fpm', 'native', 'swoole', 'fiber'];
const ASYNC_BENCH_SCENARIOS = ['sim', 'db', 'redis'];

/** @return array<string, mixed> */
function asyncBenchParseArgs(array $argv): array
{
    $options = [
        'engines' => ASYNC_BENCH_ENGINES,
        'scenarios' => ASYNC_BENCH_SCENARIOS,
        'concurrency' => [1, 16, 64],
        'latencyMs' => 50,
        'duration' => '2s',
        'warmup' => '500ms',
        'runs' => 1,
        'workers' => 4,
        'poolMax' => 16,
        'out' => null,
    ];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            echo "usage: php bench/async.php [--engines=fpm,native,swoole,fiber]\n";
            echo "  [--scenarios=sim,db,redis] [--concurrency=1,16,64] [--latency-ms=50]\n";
            echo "  [--duration=2s] [--warmup=500ms] [--runs=1] [--workers=4]\n";
            echo "  [--pool-max=16] [--out=<dir>]\n";
            echo "  Fiber requires --workers=1 and Composer autoload with Amp dependencies (BENCH_FIBER_AUTOLOAD may override the vendor path).\n";
            exit(0);
        }
        if (!str_starts_with($arg, '--')) {
            throw new InvalidArgumentException("unknown argument: {$arg}");
        }
        $parts = explode('=', substr($arg, 2), 2);
        $key = $parts[0];
        $value = $parts[1] ?? 'true';
        switch ($key) {
            case 'engines':
                $options['engines'] = array_values(array_filter(array_map('trim', explode(',', $value))));
                break;
            case 'scenarios':
                $options['scenarios'] = array_values(array_filter(array_map('trim', explode(',', $value))));
                break;
            case 'concurrency':
                $values = array_values(array_filter(array_map('trim', explode(',', $value))));
                if ($values === []) {
                    throw new InvalidArgumentException('--concurrency must list at least one integer');
                }
                $options['concurrency'] = [];
                foreach ($values as $item) {
                    if (preg_match('/^\d+$/', $item) !== 1 || (int) $item < 1) {
                        throw new InvalidArgumentException("--concurrency values must be positive integers, got: {$item}");
                    }
                    $options['concurrency'][] = (int) $item;
                }
                $options['concurrency'] = array_values(array_unique($options['concurrency']));
                break;
            case 'latency-ms':
            case 'runs':
            case 'workers':
            case 'pool-max':
                $int = (int) $value;
                if ($int < 1 || (string) $int !== $value) {
                    throw new InvalidArgumentException("--{$key} must be a positive integer, got: {$value}");
                }
                $mapped = match ($key) {
                    'latency-ms' => 'latencyMs',
                    'pool-max' => 'poolMax',
                    default => $key,
                };
                $options[$mapped] = $int;
                break;
            case 'duration':
            case 'warmup':
                asyncBenchSeconds($value);
                $options[$key] = $value;
                break;
            case 'out':
                if ($value === '') {
                    throw new InvalidArgumentException('--out must not be empty');
                }
                $options['out'] = $value;
                break;
            default:
                throw new InvalidArgumentException("unknown option: --{$key}");
        }
    }

    foreach ($options['engines'] as $engine) {
        if (!in_array($engine, ASYNC_BENCH_ENGINES, true)) {
            throw new InvalidArgumentException('unknown engine: ' . $engine . ' (known: ' . implode(',', ASYNC_BENCH_ENGINES) . ')');
        }
    }
    foreach ($options['scenarios'] as $scenario) {
        if (!in_array($scenario, ASYNC_BENCH_SCENARIOS, true)) {
            throw new InvalidArgumentException('unknown scenario: ' . $scenario . ' (known: ' . implode(',', ASYNC_BENCH_SCENARIOS) . ')');
        }
    }
    if ($options['engines'] === []) {
        throw new InvalidArgumentException('--engines must include at least one engine');
    }
    if ($options['scenarios'] === []) {
        throw new InvalidArgumentException('--scenarios must include at least one scenario');
    }
    if (count(array_unique($options['engines'])) !== count($options['engines'])) {
        throw new InvalidArgumentException('--engines must not repeat an engine');
    }
    if (count(array_unique($options['scenarios'])) !== count($options['scenarios'])) {
        throw new InvalidArgumentException('--scenarios must not repeat a scenario');
    }
    if (in_array('fiber', $options['engines'], true) && $options['workers'] !== 1) {
        throw new InvalidArgumentException('the Fiber runtime supports one worker; pass --workers=1');
    }

    return $options;
}

function asyncBenchSeconds(string $value): float
{
    if (preg_match('/^(\d+(?:\.\d+)?)(ms|s)$/', trim($value), $m) !== 1) {
        throw new InvalidArgumentException("duration must look like 500ms or 2s, got: {$value}");
    }
    $number = (float) $m[1];
    $seconds = $m[2] === 'ms' ? $number / 1000.0 : $number;
    if ($seconds <= 0.0) {
        throw new InvalidArgumentException("duration must be positive, got: {$value}");
    }

    return $seconds;
}

function asyncBenchFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new RuntimeException("cannot allocate a port: {$error}");
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
}

function asyncBenchRemoveTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}

function asyncBenchWriteFile(string $path, string $contents): void
{
    $directory = dirname($path);
    if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
        throw new RuntimeException("cannot create directory {$directory}");
    }
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException("cannot write {$path}");
    }
}

function asyncBenchCreateFixture(string $repo, string $root): void
{
    $autoload = var_export($repo . '/src/autoload.php', true);

    asyncBenchWriteFile($root . '/config/app.php', <<<'PHP'
<?php

declare(strict_types=1);

return [
    'name' => 'Stride async benchmark fixture',
    'namespace' => 'Bench\\AsyncApp\\',
    'paths' => ['app'],
    'app_module' => Bench\AsyncApp\AppModule::class,
    'debug' => false,
    'server' => [
        'runtime' => getenv('BENCH_SERVER_RUNTIME') ?: 'native',
        'task_workers' => 0,
        'max_coroutines' => 10000,
        'max_requests' => 0,
    ],
    'database' => [
        'default' => 'bench',
        'connections' => [
            'bench' => [
                'dsn' => getenv('BENCH_DB_DSN') ?: 'mysql:host=127.0.0.1;port=3306',
                'username' => getenv('BENCH_DB_USER') ?: null,
                'password' => getenv('BENCH_DB_PASSWORD') ?: null,
            ],
        ],
        'pool' => [
            'enabled' => true,
            'min' => 0,
            'max' => (int) (getenv('BENCH_POOL_MAX') ?: 64),
            'borrow_timeout_ms' => 5000,
        ],
    ],
    'cache' => [
        'driver' => 'redis',
        'host' => getenv('BENCH_REDIS_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('BENCH_REDIS_PORT') ?: 6379),
        'prefix' => 'stride:bench:',
        'pool' => [
            'enabled' => true,
            'min' => 0,
            'max' => (int) (getenv('BENCH_POOL_MAX') ?: 64),
            'borrow_timeout_ms' => 5000,
        ],
    ],
];
PHP);

    asyncBenchWriteFile($root . '/app/AppModule.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Bench\AsyncApp;

use Stride\Attributes\Module;
use Stride\Cache\Cache;
use Stride\Db\Database;

#[Module(
    bindings: [
        Database::class => OptionBDatabase::class,
        Cache::class => OptionBCache::class,
    ],
    controllers: [BenchController::class],
)]
final class AppModule {}
PHP);

    asyncBenchWriteFile($root . '/app/OptionBDatabase.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Bench\AsyncApp;

use PDO;
use Stride\Attributes\Provider;
use Stride\Config\Config;
use Stride\Db\Database;
use Stride\Db\DatabaseFactory;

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

    public function database(): Database
    {
        return $this->inner;
    }
}
PHP);

    asyncBenchWriteFile($root . '/app/OptionBCache.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Bench\AsyncApp;

use DateInterval;
use Stride\Attributes\Provider;
use Stride\Cache\Cache;
use Stride\Cache\CacheFactory;
use Stride\Config\Config;

#[Provider]
final class OptionBCache implements Cache
{
    private readonly Cache $inner;

    public function __construct(Config $config)
    {
        $this->inner = CacheFactory::create($config);
    }

    public function backingClass(): string
    {
        return $this->inner::class;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->inner->get($key, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        return $this->inner->set($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->inner->delete($key);
    }

    public function has(string $key): bool
    {
        return $this->inner->has($key);
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    public function cache(): Cache
    {
        return $this->inner;
    }
}
PHP);

    asyncBenchWriteFile($root . '/app/BenchRedis.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Bench\AsyncApp;

use Redis;
use RuntimeException;
use Stride\Attributes\Provider;
use Stride\Config\Config;
use Throwable;

#[Provider]
final class BenchRedis
{
    public function __construct(private readonly Config $config) {}

    public function block(int $ms): void
    {
        $host = $this->config->string('cache.host', '127.0.0.1');
        $port = $this->config->int('cache.port', 6379);
        if (class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync()
            && get_class(\Stride\Async\Async::runtime()) === 'Stride\\AsyncFiber\\FiberRuntime') {
            $address = str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host;
            $redisConfig = \Amp\Redis\RedisConfig::fromUri("tcp://{$address}:{$port}")->withTimeout(2.0);
            $password = $this->config->get('cache.password');
            if (is_string($password) && $password !== '') {
                $redisConfig = $redisConfig->withPassword($password);
            }
            $database = $this->config->get('cache.database');
            if (is_int($database) && $database > 0) {
                $redisConfig = $redisConfig->withDatabase($database);
            }
            $client = \Amp\Redis\createRedisClient($redisConfig);
            $client->execute('BLPOP', 'stride:bench:never', max(0.001, $ms / 1000));

            return;
        }

        $client = new Redis();
        if (!$client->connect($host, $port, 2.0)) {
            throw new RuntimeException("cannot connect to Redis at {$host}:{$port}");
        }
        $password = $this->config->get('cache.password');
        if (is_string($password) && $password !== '' && !$client->auth($password)) {
            throw new RuntimeException('Redis authentication failed.');
        }
        $database = $this->config->get('cache.database');
        if (is_int($database) && $database > 0 && !$client->select($database)) {
            throw new RuntimeException("cannot select Redis database {$database}");
        }
        try {
            $client->blPop(['stride:bench:never'], max(0.001, $ms / 1000));
        } finally {
            try {
                $client->close();
            } catch (Throwable) {
                // ignore close errors while tearing down the per-request client
            }
        }
    }
}
PHP);

    asyncBenchWriteFile($root . '/app/BenchController.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Bench\AsyncApp;

use RuntimeException;
use Stride\Async\Async;
use Stride\Async\Context;
use Stride\Async\Db\PooledPdoDatabase;
use Stride\Async\Cache\PooledRedisCache;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Cache\Cache;
use Stride\Db\Database;
use Stride\Http\Response;

#[Controller]
final class BenchController
{
    public function __construct(
        private readonly Database $db,
        private readonly OptionBDatabase $optionDb,
        private readonly Cache $cache,
        private readonly OptionBCache $optionCache,
        private readonly BenchRedis $redis,
    ) {}

    /** @return array{ok: bool} */
    #[Get('/health')]
    public function health(): array
    {
        return ['ok' => true];
    }

    /** @return array{isAsync: bool, dbClass: string, cacheClass: string, driver: string} */
    #[Get('/runtime')]
    public function runtime(): array
    {
        return [
            'isAsync' => Async::isAsync(),
            'dbClass' => $this->optionDb->backingClass(),
            'cacheClass' => $this->optionCache->backingClass(),
            'driver' => $this->db->driverName(),
        ];
    }

    /** @return array{sleptMs: int} */
    #[Get('/sim')]
    public function sim(int $ms = 50): array
    {
        Async::sleep($ms / 1000);

        return ['sleptMs' => $ms];
    }

    /** @return array{waitedMs: int, driver: string} */
    #[Get('/db')]
    public function db(int $ms = 50): array
    {
        $driver = $this->db->driverName();
        $seconds = $ms / 1000;
        if ($driver === 'mysql') {
            $this->db->fetchOne('SELECT SLEEP(?)', [$seconds]);
        } elseif ($driver === 'pgsql') {
            $this->db->fetchOne('SELECT pg_sleep(CAST(? AS double precision))', [$seconds]);
        } else {
            throw new RuntimeException("db benchmark requires mysql or pgsql, got driver: {$driver}");
        }

        return ['waitedMs' => $ms, 'driver' => $driver];
    }

    /** @return array{waitedMs: int} */
    #[Get('/redis')]
    public function redis(int $ms = 50): array
    {
        $this->redis->block($ms);

        return ['waitedMs' => $ms];
    }

    /** @return array{ok: bool} */
    #[Get('/read')]
    public function read(): array
    {
        $row = $this->db->fetchOne('SELECT 1 AS ok');

        return ['ok' => $row !== null && ($row['ok'] ?? null) === 1];
    }

    /** @return array{ok: bool} */
    #[Get('/cache')]
    public function cacheRoundTrip(): array
    {
        $key = 'soak:' . bin2hex(random_bytes(12));
        $value = bin2hex(random_bytes(8));
        $stored = $this->cache->set($key, $value, 5);
        $read = $this->cache->get($key);
        $deleted = $this->cache->delete($key);

        return ['ok' => $stored && $read === $value && $deleted];
    }

    /** @return array{id: int, payload: string} */
    #[Get('/write')]
    public function write(): array
    {
        $id = (int) $this->db->insert('INSERT INTO __SOAK_TABLE__ (payload) VALUES (?)', ['soak']);
        $row = $this->db->fetchOne('SELECT payload FROM __SOAK_TABLE__ WHERE id = ?', [$id]);

        return ['id' => $id, 'payload' => (string) ($row['payload'] ?? '')];
    }

    /** @return array{tx: array{id: int, payload: string}} */
    #[Get('/tx')]
    public function tx(): array
    {
        $result = $this->db->transaction(static function (Database $tx): array {
            $id = (int) $tx->insert('INSERT INTO __SOAK_TABLE__ (payload) VALUES (?)', ['tx']);
            $row = $tx->fetchOne('SELECT payload FROM __SOAK_TABLE__ WHERE id = ?', [$id]);

            return ['id' => $id, 'payload' => (string) ($row['payload'] ?? '')];
        });

        return ['tx' => $result];
    }

    /** @return array{isolated: bool} */
    #[Get('/context')]
    public function contextIsolation(): array
    {
        $prior = Context::getLocal('soak.context');
        $token = bin2hex(random_bytes(12));
        Context::setLocal('soak.context', $token);
        Async::sleep(0.001);

        return ['isolated' => $prior === null && Context::getLocal('soak.context') === $token];
    }

    /** @return array{never: bool} */
    #[Get('/error')]
    public function error(): array
    {
        $this->db->fetchOne('SELECT * FROM stride_async_soak_missing');

        return ['never' => true];
    }

    /** @return Response */
    #[Get('/sse')]
    public function sse(): Response
    {
        return Response::stream((static function (): \Generator {
            yield 'event: tick1' . "\n" . "data: chunk 1\n\n";
            Async::sleep(0.5);
            yield 'event: tick2' . "\n" . "data: chunk 2\n\n";
            yield 'event: tick3' . "\n" . "data: chunk 3\n\n";
            yield 'event: tick4' . "\n" . "data: chunk 4\n\n";
        })());
    }

    /** @return array<string, mixed> */
    #[Get('/pool')]
    public function pool(): array
    {
        $report = [
            'contextBleed' => Context::hasAny(),
            'dbClass' => $this->optionDb->backingClass(),
            'cacheClass' => $this->optionCache->backingClass(),
        ];
        $db = $this->optionDb->database();
        if ($db instanceof PooledPdoDatabase) {
            $report['db'] = $db->poolStats();
        }
        $cache = $this->optionCache->cache();
        if ($cache instanceof PooledRedisCache) {
            $report['cache'] = $cache->poolStats();
        }
        if (class_exists('Swoole\Coroutine')) {
            $report['coroutineNum'] = \Swoole\Coroutine::stats()['coroutine_num'] ?? null;
        }

        return $report;
    }
}
PHP);

    asyncBenchWriteFile($root . '/public/index.php', <<<PHP
<?php

declare(strict_types=1);

use Bench\\AsyncApp\\AppModule;
use Stride\\Application;

\$root = dirname(__DIR__);
\$autoload = getenv('STRIDE_AUTOLOAD');
if (is_string(\$autoload) && \$autoload !== '' && is_file(\$autoload)) {
    require \$autoload;
} else {
    require {$autoload};
}

Application::create(AppModule::class, root: \$root)->run();
PHP);

    asyncBenchWriteFile($root . '/server.php', <<<PHP
<?php

declare(strict_types=1);

use Bench\\AsyncApp\\AppModule;
use Stride\\Application;

\$root = __DIR__;
\$autoload = getenv('STRIDE_AUTOLOAD');
if (is_string(\$autoload) && \$autoload !== '' && is_file(\$autoload)) {
    require \$autoload;
} else {
    require {$autoload};
}

Application::serveModule(
    appModule: AppModule::class,
    root: \$root,
    host: getenv('BENCH_HOST') ?: '127.0.0.1',
    port: (int) (getenv('BENCH_PORT') ?: 8080),
    workers: (int) (getenv('BENCH_WORKERS') ?: 1),
    runtime: getenv('BENCH_SERVER_RUNTIME') ?: 'native',
);
PHP);
}

function asyncBenchCompileFixture(string $root): void
{
    $config = require $root . '/config/app.php';
    if (!is_array($config)) {
        throw new RuntimeException('fixture config did not return an array');
    }
    $result = (new \Stride\Compiler\Compiler($root, $config))->compile();
    if (!$result->ok()) {
        $messages = array_map(
            static fn ($diagnostic): string => $diagnostic->message,
            $result->diagnostics->all(),
        );

        throw new RuntimeException("fixture compilation failed:\n" . implode("\n", $messages));
    }
    $cache = $root . '/var/cache/stride';
    foreach ([
        'app.php' => $result->appFile,
        'routes.json' => $result->routesJson,
        'manifest.php' => $result->manifestFile,
        'preload.php' => $result->preloadFile,
    ] as $name => $contents) {
        asyncBenchWriteFile($cache . '/' . $name, $contents);
    }
}

/** @return array<string, string> */
function asyncBenchEnvironment(string $repo, array $options, string $root, string $runtime): array
{
    $environment = getenv();
    if (!is_array($environment)) {
        $environment = [];
    }

    return array_merge($environment, [
        'STRIDE_AUTOLOAD' => $repo . '/src/autoload.php',
        'BENCH_ROOT' => $root,
        'BENCH_SERVER_RUNTIME' => $runtime,
        'BENCH_WORKERS' => (string) $options['workers'],
        'BENCH_POOL_MAX' => (string) $options['poolMax'],
        'BENCH_REDIS_HOST' => (string) (getenv('BENCH_REDIS_HOST') ?: '127.0.0.1'),
        'BENCH_REDIS_PORT' => (string) (getenv('BENCH_REDIS_PORT') ?: '6379'),
        'APP_ENV' => 'prod',
        'APP_DEBUG' => '0',
    ]);
}

function asyncBenchStrideExtension(string $repo): string
{
    $environment = getenv('STRIDE_EXTENSION');
    if (is_string($environment) && $environment !== '') {
        if (!is_file($environment)) {
            throw new RuntimeException("STRIDE_EXTENSION points to a missing file: {$environment}");
        }

        return $environment;
    }
    foreach ([
        $repo . '/ext/target/release/libstride_ext.so',
        $repo . '/ext/target/release/libstride_ext.dylib',
    ] as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    throw new RuntimeException('stride extension not found; build ext/ or set STRIDE_EXTENSION');
}

/**
 * @param list<int> $rootPids
 * @return list<int>
 */
function asyncBenchProcessTree(array $rootPids): array
{
    $byParent = [];
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
        $stat = @file_get_contents($statFile);
        if (!is_string($stat)) {
            continue;
        }
        $close = strrpos($stat, ')');
        if ($close === false) {
            continue;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 2))) ?: [];
        if (isset($fields[1]) && is_numeric($fields[1])) {
            $pid = (int) basename(dirname($statFile));
            $byParent[(int) $fields[1]][] = $pid;
        }
    }

    $pids = [];
    $queue = $rootPids;
    while ($queue !== []) {
        $pid = array_shift($queue);
        if (isset($pids[$pid])) {
            continue;
        }
        $pids[$pid] = true;
        foreach ($byParent[$pid] ?? [] as $child) {
            $queue[] = $child;
        }
    }

    return array_keys($pids);
}

/**
 * Sum PSS (proportional set size) across the server process tree so shared
 * pages are not counted once per process like summed VmRSS would be.
 *
 * @param list<int> $rootPids
 */
function asyncBenchPssKiB(array $rootPids): int
{
    $total = 0;
    foreach (asyncBenchProcessTree($rootPids) as $pid) {
        $rollup = @file_get_contents("/proc/{$pid}/smaps_rollup");
        if (is_string($rollup) && preg_match('/^Pss:\s+(\d+)\s+kB/m', $rollup, $match) === 1) {
            $total += (int) $match[1];
        }
    }

    return $total;
}

/** @return array{status:int, headers:array<string, string>, body:string} */
function asyncBenchHttp(string $url, int $timeout = 5): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'ignore_errors' => true,
        'timeout' => $timeout,
        'follow_location' => 0,
    ]]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    $headers = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\d+\.\d+ (\d+)#', $line, $match) === 1) {
            $status = (int) $match[1];
            continue;
        }
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    return ['status' => $status, 'headers' => $headers, 'body' => is_string($body) ? $body : ''];
}

/**
 * @param list<resource> $processes
 */
function asyncBenchWaitReady(string $baseUrl, array $processes, string $runDir): void
{
    for ($attempt = 0; $attempt < 150; $attempt++) {
        foreach ($processes as $process) {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $logs = '';
                    foreach (['server.err', 'fpm-error.log', 'nginx-error.log', 'php-fpm.err', 'nginx.err'] as $log) {
                        $path = $runDir . '/' . $log;
                        if (is_file($path)) {
                            $logs .= "\n--- {$log} ---\n" . (string) @file_get_contents($path);
                        }
                    }
                    throw new RuntimeException("server exited early with code {$status['exitcode']}{$logs}");
                }
            }
        }
        try {
            $response = asyncBenchHttp($baseUrl . '/health', 2);
            if ($response['status'] === 200) {
                usleep(250_000);

                return;
            }
        } catch (Throwable) {
            // not ready yet
        }
        usleep(100_000);
    }

    throw new RuntimeException("server did not become ready at {$baseUrl}/health");
}

/**
 * @param list<mixed> $processes
 * @return list<int>
 */
function asyncBenchRootPids(array $processes): array
{
    $pids = [];
    foreach ($processes as $process) {
        if (is_resource($process)) {
            $status = proc_get_status($process);
            if (($status['running'] ?? false) && is_int($status['pid'] ?? null)) {
                $pids[] = $status['pid'];
            }
        }
    }

    return $pids;
}

function asyncBenchStopProcess(mixed $process, int $signal): ?int
{
    if (!is_resource($process)) {
        return null;
    }
    $exit = null;
    proc_terminate($process, $signal);
    for ($i = 0; $i < 100; $i++) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $exit = is_int($status['exitcode'] ?? null) ? $status['exitcode'] : null;
            break;
        }
        usleep(50_000);
    }
    if ($exit === null) {
        proc_terminate($process, 9);
        usleep(100_000);
    }
    proc_close($process);

    return $exit;
}

/**
 * @return array{url:string, processes:list<mixed>, signals:list<int>, root_pids:list<int>, run_dir:string}
 */
function asyncBenchStartFpm(string $root, string $repo, array $options, string $runDir): array
{
    $httpPort = asyncBenchFreePort();
    $fpmPort = asyncBenchFreePort();
    while ($fpmPort === $httpPort) {
        $fpmPort = asyncBenchFreePort();
    }

    $fpmBin = '';
    foreach (['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm'] as $candidate) {
        $found = trim((string) shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
        if ($found !== '' && is_executable($found)) {
            $fpmBin = $found;
            break;
        }
    }
    $nginxBin = trim((string) shell_exec('command -v nginx 2>/dev/null'));
    if ($fpmBin === '' || !is_executable($fpmBin)) {
        throw new RuntimeException('php-fpm binary not found');
    }
    if ($nginxBin === '' || !is_executable($nginxBin)) {
        throw new RuntimeException('nginx binary not found');
    }

    $user = (string) (getenv('USER') ?: 'www-data');
    $group = $user;
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $info = posix_getpwuid(posix_geteuid());
        if (is_array($info)) {
            $user = (string) ($info['name'] ?? $user);
            if (function_exists('posix_getgrgid') && isset($info['gid'])) {
                $gr = posix_getgrgid((int) $info['gid']);
                if (is_array($gr) && isset($gr['name'])) {
                    $group = (string) $gr['name'];
                }
            }
        }
    }

    $workers = (int) $options['workers'];
    $docroot = $root . '/public';
    $fpmConf = <<<CONF
        [global]
        pid = {$runDir}/php-fpm.pid
        error_log = {$runDir}/php-fpm-error.log
        daemonize = no

        [www]
        user = {$user}
        group = {$group}
        listen = 127.0.0.1:{$fpmPort}
        listen.owner = {$user}
        listen.group = {$group}
        ; keep the parent process environment (BENCH_* vars) in workers
        clear_env = no
        pm = static
        pm.max_children = {$workers}
        pm.max_requests = 0
        php_admin_value[error_log] = {$runDir}/fpm-error.log
        php_admin_flag[log_errors] = on
        php_admin_value[display_errors] = Off
        php_admin_value[opcache.enable] = 1
        php_admin_value[opcache.memory_consumption] = 128
        php_admin_value[opcache.max_accelerated_files] = 20000
        php_admin_value[opcache.validate_timestamps] = 0
        php_admin_value[opcache.jit] = off
        CONF;
    asyncBenchWriteFile($runDir . '/php-fpm.conf', $fpmConf);

    $fastcgiParams = <<<'PARAMS'
        fastcgi_param QUERY_STRING $query_string;
        fastcgi_param REQUEST_METHOD $request_method;
        fastcgi_param CONTENT_TYPE $content_type;
        fastcgi_param CONTENT_LENGTH $content_length;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param SCRIPT_NAME $fastcgi_script_name;
        fastcgi_param PATH_INFO $fastcgi_path_info;
        fastcgi_param REQUEST_URI $request_uri;
        fastcgi_param DOCUMENT_URI $document_uri;
        fastcgi_param DOCUMENT_ROOT $document_root;
        fastcgi_param SERVER_PROTOCOL $server_protocol;
        fastcgi_param REQUEST_SCHEME $scheme;
        fastcgi_param HTTPS $https if_not_empty;
        fastcgi_param GATEWAY_INTERFACE CGI/1.1;
        fastcgi_param SERVER_SOFTWARE nginx;
        fastcgi_param REMOTE_ADDR $remote_addr;
        fastcgi_param REMOTE_PORT $remote_port;
        fastcgi_param SERVER_ADDR $server_addr;
        fastcgi_param SERVER_PORT $server_port;
        fastcgi_param SERVER_NAME $server_name;
        fastcgi_param REDIRECT_STATUS 200;
        PARAMS;
    asyncBenchWriteFile($runDir . '/fastcgi_params', $fastcgiParams);

    $mimeInclude = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : '';
    $nginxConf = <<<CONF
        pid {$runDir}/nginx.pid;
        error_log {$runDir}/nginx-error.log warn;
        events { worker_connections 1024; }
        http {
            {$mimeInclude}access_log off;
            client_body_temp_path {$runDir}/client_body;
            proxy_temp_path {$runDir}/proxy;
            fastcgi_temp_path {$runDir}/fastcgi;
            uwsgi_temp_path {$runDir}/uwsgi;
            scgi_temp_path {$runDir}/scgi;
            server {
                listen 127.0.0.1:{$httpPort};
                root {$docroot};
                index index.php;
                location / { try_files \$uri /index.php\$is_args\$args; }
                location ~ \\.php\$ {
                    fastcgi_pass 127.0.0.1:{$fpmPort};
                    fastcgi_index index.php;
                    include {$runDir}/fastcgi_params;
                }
            }
        }
        CONF;
    asyncBenchWriteFile($runDir . '/nginx.conf', $nginxConf);
    $test = asyncBenchRunCommand([$nginxBin, '-t', '-c', $runDir . '/nginx.conf', '-p', $runDir]);
    if ($test['code'] !== 0) {
        throw new RuntimeException('nginx config invalid: ' . $test['stderr'] . $test['stdout']);
    }

    $env = asyncBenchEnvironment($repo, $options, $root, 'fpm');
    $fpmOut = fopen($runDir . '/php-fpm.out', 'w');
    $fpmErr = fopen($runDir . '/php-fpm.err', 'w');
    $fpm = proc_open(
        [$fpmBin, '-y', $runDir . '/php-fpm.conf', '-F'],
        [0 => ['pipe', 'r'], 1 => $fpmOut, 2 => $fpmErr],
        $fpmPipes,
        $runDir,
        $env,
    );
    if (!is_resource($fpm)) {
        throw new RuntimeException('cannot start php-fpm');
    }
    fclose($fpmPipes[0]);
    fclose($fpmOut);
    fclose($fpmErr);

    $nginxOut = fopen($runDir . '/nginx.out', 'w');
    $nginxErr = fopen($runDir . '/nginx.err', 'w');
    $nginx = proc_open(
        [$nginxBin, '-c', $runDir . '/nginx.conf', '-p', $runDir, '-g', 'daemon off;'],
        [0 => ['pipe', 'r'], 1 => $nginxOut, 2 => $nginxErr],
        $nginxPipes,
        $runDir,
        $env,
    );
    if (!is_resource($nginx)) {
        asyncBenchStopProcess($fpm, 15);
        throw new RuntimeException('cannot start nginx');
    }
    fclose($nginxPipes[0]);
    fclose($nginxOut);
    fclose($nginxErr);

    return [
        'url' => 'http://127.0.0.1:' . $httpPort,
        'processes' => [$nginx, $fpm],
        'signals' => [3, 15],
        'root_pids' => asyncBenchRootPids([$nginx, $fpm]),
        'run_dir' => $runDir,
    ];
}

/**
 * @return array{url:string, processes:list<mixed>, signals:list<int>, root_pids:list<int>, run_dir:string}
 */
function asyncBenchStartWorker(string $engine, string $root, string $repo, array $options, string $runDir): array
{
    $port = asyncBenchFreePort();
    $command = [PHP_BINARY];
    if ($engine === 'native') {
        $command[] = '-d';
        $command[] = 'extension=' . asyncBenchStrideExtension($repo);
    } elseif ($engine === 'fiber') {
        $autoload = getenv('BENCH_FIBER_AUTOLOAD');
        if (!is_string($autoload) || $autoload === '') {
            $autoload = $repo . '/vendor/autoload.php';
        }
        if (!is_file($autoload)) {
            throw new RuntimeException(
                'Fiber benchmarks require Composer autoload with Amp dependencies; set BENCH_FIBER_AUTOLOAD if it is not in the repository vendor directory.',
            );
        }
        $command[] = '-d';
        $command[] = 'auto_prepend_file=' . $autoload;
    }
    $command[] = $root . '/server.php';

    $env = asyncBenchEnvironment($repo, $options, $root, $engine);
    $env['BENCH_HOST'] = '127.0.0.1';
    $env['BENCH_PORT'] = (string) $port;

    $out = fopen($runDir . '/server.out', 'w');
    $err = fopen($runDir . '/server.err', 'w');
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => $out, 2 => $err],
        $pipes,
        $root,
        $env,
    );
    if (!is_resource($process)) {
        throw new RuntimeException("cannot start {$engine} worker server");
    }
    fclose($pipes[0]);
    fclose($out);
    fclose($err);

    return [
        'url' => 'http://127.0.0.1:' . $port,
        'processes' => [$process],
        'signals' => [15],
        'root_pids' => asyncBenchRootPids([$process]),
        'run_dir' => $runDir,
    ];
}

/**
 * @param array{url:string, processes:list<mixed>, signals:list<int>, root_pids:list<int>, run_dir:string} $server
 */
function asyncBenchStartServer(string $engine, string $root, string $repo, array $options, string $runDir): array
{
    if (!is_dir($runDir) && !mkdir($runDir, 0777, true) && !is_dir($runDir)) {
        throw new RuntimeException("cannot create run directory {$runDir}");
    }

    return $engine === 'fpm'
        ? asyncBenchStartFpm($root, $repo, $options, $runDir)
        : asyncBenchStartWorker($engine, $root, $repo, $options, $runDir);
}

/**
 * @param array{url:string, processes:list<mixed>, signals:list<int>, root_pids:list<int>, run_dir:string} $server
 * @return list<?int>
 */
function asyncBenchStopServer(array $server): array
{
    $exits = [];
    foreach ($server['processes'] as $index => $process) {
        $exits[] = asyncBenchStopProcess($process, $server['signals'][$index] ?? 15);
    }

    return $exits;
}

/**
 * @return array{code:int, stdout:string, stderr:string}
 */
function asyncBenchRunCommand(array $command): array
{
    $stdout = tmpfile();
    $stderr = tmpfile();
    if ($stdout === false || $stderr === false) {
        throw new RuntimeException('cannot create temporary files for command');
    }
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes);
    if (!is_resource($process)) {
        fclose($stdout);
        fclose($stderr);
        throw new RuntimeException('cannot start command: ' . implode(' ', $command));
    }
    fclose($pipes[0]);
    $code = proc_close($process);
    rewind($stdout);
    rewind($stderr);
    $out = (string) stream_get_contents($stdout);
    $err = (string) stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);

    return ['code' => $code, 'stdout' => $out, 'stderr' => $err];
}

function asyncBenchPercentile(array $sorted, float $percentile): float
{
    $count = count($sorted);
    if ($count === 0) {
        return 0.0;
    }
    $index = (int) ceil(($percentile / 100.0) * $count) - 1;
    $index = max(0, min($count - 1, $index));

    return (float) $sorted[$index];
}

/**
 * @param list<int> $rootPids
 * @return array<string, mixed>
 */
function asyncBenchLoad(string $url, int $concurrency, float $seconds, array $rootPids): array
{
    $multi = curl_multi_init();
    if ($multi === false) {
        throw new RuntimeException('cannot initialize curl multi handle');
    }

    /** @var array<int, \CurlHandle> $handles */
    $handles = [];
    /** @var array<int, int> $handleIds */
    $handleIds = [];
    /** @var array<int, int> $starts */
    $starts = [];
    $active = 0;
    $attempts = 0;
    $latencies = [];
    $errors = 0;
    $statusCounts = [];
    $peakPss = asyncBenchPssKiB($rootPids);
    $started = hrtime(true);
    $deadline = $started + (int) round($seconds * 1_000_000_000);
    $lastSample = $started;

    $initHandle = static function () use ($url): \CurlHandle {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new RuntimeException("cannot initialize curl handle for {$url}");
        }
        curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => 10_000,
            CURLOPT_NOSIGNAL => true,
        ]);

        return $handle;
    };

    for ($i = 0; $i < $concurrency; $i++) {
        $handle = $initHandle();
        $handles[$i] = $handle;
        $handleIds[spl_object_id($handle)] = $i;
        $starts[$i] = hrtime(true);
        curl_multi_add_handle($multi, $handle);
        $active++;
        $attempts++;
    }

    while ($active > 0) {
        do {
            $mrc = curl_multi_exec($multi, $running);
        } while ($mrc === CURLM_CALL_MULTI_PERFORM);

        while (($info = curl_multi_info_read($multi)) !== false) {
            $handle = $info['handle'];
            $id = $handleIds[spl_object_id($handle)] ?? null;
            if ($id === null) {
                continue;
            }
            $finishedAt = hrtime(true);
            $latencies[] = ($finishedAt - $starts[$id]) / 1_000_000;
            $code = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $result = (int) $info['result'];
            if ($result !== CURLE_OK) {
                $errors++;
                $statusCounts['curl_' . $result] = ($statusCounts['curl_' . $result] ?? 0) + 1;
            } else {
                $statusCounts[(string) $code] = ($statusCounts[(string) $code] ?? 0) + 1;
                if ($code < 200 || $code >= 300) {
                    $errors++;
                }
            }
            curl_multi_getcontent($handle);
            curl_multi_remove_handle($multi, $handle);
            $active--;

            if ($finishedAt < $deadline) {
                $starts[$id] = hrtime(true);
                curl_multi_add_handle($multi, $handle);
                $active++;
                $attempts++;
            }
        }

        $now = hrtime(true);
        if ($now - $lastSample >= 250_000_000) {
            $pss = asyncBenchPssKiB($rootPids);
            if ($pss > $peakPss) {
                $peakPss = $pss;
            }
            $lastSample = $now;
        }

        if ($active > 0) {
            $selected = curl_multi_select($multi, 0.05);
            if ($selected === -1) {
                usleep(1_000);
            }
        }
    }

    $elapsed = (hrtime(true) - $started) / 1e9;
    $afterPss = asyncBenchPssKiB($rootPids);
    if ($afterPss > $peakPss) {
        $peakPss = $afterPss;
    }

    foreach ($handles as $handle) {
        curl_close($handle);
    }
    curl_multi_close($multi);

    $count = count($latencies);
    sort($latencies);
    $mean = $count > 0 ? array_sum($latencies) / $count : 0.0;

    return [
        'requests' => $count,
        'attempts' => $attempts,
        'elapsed_seconds' => $elapsed,
        'rps' => $elapsed > 0.0 ? $count / $elapsed : 0.0,
        'median_ms' => asyncBenchPercentile($latencies, 50),
        'p50_ms' => asyncBenchPercentile($latencies, 50),
        'p95_ms' => asyncBenchPercentile($latencies, 95),
        'p99_ms' => asyncBenchPercentile($latencies, 99),
        'mean_ms' => $mean,
        'max_ms' => $count > 0 ? (float) $latencies[$count - 1] : 0.0,
        'errors' => $errors,
        'error_rate_percent' => $count > 0 ? ($errors / $count) * 100.0 : 0.0,
        'status_counts' => $statusCounts,
        'pss_peak_kib' => $peakPss,
        'pss_after_kib' => $afterPss,
    ];
}

/**
 * @param list<array<string, mixed>> $runs
 * @return array<string, mixed>
 */
function asyncBenchAggregateRuns(array $runs): array
{
    $medianOf = static function (string $key) use ($runs): float {
        $values = array_map(static fn (array $run): float => (float) $run[$key], $runs);
        sort($values);
        $count = count($values);
        if ($count === 0) {
            return 0.0;
        }
        if ($count % 2 === 1) {
            return $values[intdiv($count, 2)];
        }

        return ($values[intdiv($count, 2) - 1] + $values[intdiv($count, 2)]) / 2.0;
    };

    $totalRequests = 0;
    $totalErrors = 0;
    $peakPss = 0;
    $statusCounts = [];
    foreach ($runs as $run) {
        $totalRequests += (int) $run['requests'];
        $totalErrors += (int) $run['errors'];
        $peakPss = max($peakPss, (int) $run['pss_peak_kib']);
        foreach ((array) $run['status_counts'] as $code => $count) {
            $statusCounts[$code] = ($statusCounts[$code] ?? 0) + (int) $count;
        }
    }

    return [
        'runs' => count($runs),
        'requests' => $totalRequests,
        'rps' => $medianOf('rps'),
        'median_ms' => $medianOf('median_ms'),
        'p50_ms' => $medianOf('p50_ms'),
        'p95_ms' => $medianOf('p95_ms'),
        'p99_ms' => $medianOf('p99_ms'),
        'mean_ms' => $medianOf('mean_ms'),
        'max_ms' => $medianOf('max_ms'),
        'errors' => $totalErrors,
        'error_rate_percent' => $totalRequests > 0 ? ($totalErrors / $totalRequests) * 100.0 : 0.0,
        'status_counts' => $statusCounts,
        'pss_peak_kib' => $peakPss,
        'raw_runs' => $runs,
    ];
}

/** @return array<string, mixed> */
function asyncBenchVerifyRuntime(string $baseUrl, string $engine): array
{
    $response = asyncBenchHttp($baseUrl . '/runtime');
    if ($response['status'] !== 200) {
        throw new RuntimeException("runtime probe failed: HTTP {$response['status']} {$response['body']}");
    }
    $data = json_decode($response['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('runtime probe returned invalid JSON: ' . $response['body']);
    }
    $expectedDb = match ($engine) {
        'swoole' => 'Stride\\Async\\Db\\PooledPdoDatabase',
        'fiber' => 'Stride\\AsyncFiber\\Db\\AmpDatabase',
        default => 'Stride\\Db\\PdoDatabase',
    };
    if (($data['dbClass'] ?? null) !== $expectedDb) {
        throw new RuntimeException(
            "runtime probe expected dbClass {$expectedDb}, got " . (string) ($data['dbClass'] ?? 'missing'),
        );
    }
    $isAsync = in_array($engine, ['swoole', 'fiber'], true);
    if (($data['isAsync'] ?? null) !== $isAsync) {
        throw new RuntimeException(
            'runtime probe expected isAsync=' . ($isAsync ? 'true' : 'false')
            . ', got ' . json_encode($data['isAsync'] ?? null),
        );
    }
    if ($engine === 'fiber' && ($data['cacheClass'] ?? null) !== 'Stride\\AsyncFiber\\Cache\\FiberRedisCache') {
        throw new RuntimeException(
            'runtime probe expected FiberRedisCache, got ' . (string) ($data['cacheClass'] ?? 'missing'),
        );
    }

    return $data;
}

function asyncBenchVerifyScenario(string $baseUrl, string $scenario, int $latencyMs): void
{
    $path = match ($scenario) {
        'sim' => '/sim?ms=' . $latencyMs,
        'db' => '/db?ms=' . $latencyMs,
        'redis' => '/redis?ms=' . $latencyMs,
        default => throw new RuntimeException("unknown scenario {$scenario}"),
    };
    $response = asyncBenchHttp($baseUrl . $path, 10);
    if ($response['status'] !== 200) {
        throw new RuntimeException("scenario {$scenario} verify failed: HTTP {$response['status']} {$response['body']}");
    }
    $decoded = json_decode($response['body'], true);
    if (!is_array($decoded)) {
        throw new RuntimeException("scenario {$scenario} returned invalid JSON: {$response['body']}");
    }
    if ($scenario !== 'sim' && ($decoded['waitedMs'] ?? null) !== $latencyMs) {
        throw new RuntimeException("scenario {$scenario} unexpected payload: {$response['body']}");
    }
}

function asyncBenchMiB(int $kib): string
{
    return number_format($kib / 1024, 1);
}

function asyncBenchDbMaxConnections(string $dsn, ?string $user, ?string $password): ?int
{
    try {
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 3,
        ]);
    } catch (Throwable $error) {
        throw new RuntimeException('cannot connect to database for pool budget check: ' . $error->getMessage(), 0, $error);
    }
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql = $driver === 'pgsql' ? 'SHOW max_connections' : 'SELECT @@max_connections';
    $statement = $pdo->query($sql);
    $value = $statement !== false ? $statement->fetchColumn() : null;

    return is_numeric($value) ? (int) $value : null;
}

function asyncBenchRenderReport(array $data): string
{
    $lines = [];
    $lines[] = '# Stride async I/O concurrency benchmark — ' . $data['date'];
    $lines[] = '';
    $lines[] = sprintf(
        'PHP %s (%s), CPU threads: %d, latency %d ms, workers %d, pool max %d, duration %s, warmup %s, %s.',
        $data['environment']['php_version'],
        $data['environment']['php_zts'] ? 'ZTS' : 'NTS',
        $data['environment']['cpus'],
        $data['options']['latency_ms'],
        $data['options']['workers'],
        $data['options']['pool_max'],
        $data['options']['duration'],
        $data['options']['warmup'],
        $data['environment']['swoole_version'] !== null
            ? 'Swoole ' . $data['environment']['swoole_version']
            : 'Swoole unavailable',
    );
    $lines[] = '';
    $lines[] = '**Percentiles are per-request latency in milliseconds from curl_multi against a single '
        . 'fixture app; req/s is the median across repeated runs; memory is summed PSS (proportional set size) '
        . 'from /proc/<pid>/smaps_rollup across the server process tree, not summed VmRSS.**';
    $lines[] = '';
    $budget = (int) $data['options']['workers'] * (int) $data['options']['pool_max'];
    $lines[] = sprintf(
        'Pooled DB connection budget is `workers * pool-max = %d * %d = %d`%s.',
        $data['options']['workers'],
        $data['options']['pool_max'],
        $budget,
        $data['environment']['db_max_connections'] !== null
            ? ' (database max_connections = ' . $data['environment']['db_max_connections'] . ')'
            : '',
    );
    $lines[] = '';
    $lines[] = '| Engine | Scenario | Concurrency | Requests | req/s | median / p50 ms | p95 ms | p99 ms | Error rate | Peak PSS MiB |';
    $lines[] = '|---|---|---:|---:|---:|---:|---:|---:|---:|---:|';
    foreach ($data['results'] as $engine => $scenarios) {
        foreach ($scenarios as $scenario => $byConcurrency) {
            foreach ($byConcurrency as $concurrency => $row) {
                $lines[] = sprintf(
                    '| %s | %s | %d | %d | %s | %.2f | %.2f | %.2f | %.2f%% | %s |',
                    $engine,
                    $scenario,
                    (int) $concurrency,
                    (int) $row['requests'],
                    number_format((float) $row['rps'], 1),
                    (float) $row['median_ms'],
                    (float) $row['p95_ms'],
                    (float) $row['p99_ms'],
                    (float) $row['error_rate_percent'],
                    asyncBenchMiB((int) $row['pss_peak_kib']),
                );
            }
        }
    }
    $lines[] = '';
    $lines[] = 'Runtime verification probes:';
    $lines[] = '';
    foreach ($data['runtime_probes'] as $engine => $probe) {
        $lines[] = sprintf(
            '- **%s**: `isAsync=%s`, database `%s`, cache `%s`, driver `%s`',
            $engine,
            ($probe['isAsync'] ?? false) ? 'true' : 'false',
            (string) ($probe['dbClass'] ?? 'n/a'),
            (string) ($probe['cacheClass'] ?? 'n/a'),
            (string) ($probe['driver'] ?? 'n/a'),
        );
    }
    $lines[] = '';

    return implode("\n", $lines);
}

function asyncBenchMain(array $argv): int
{
    $options = asyncBenchParseArgs($argv);
    $repo = dirname(__DIR__);
    $date = date('Y-m-d');
    $outDir = $options['out'] ?? $repo . '/bench/results/' . $date . '-async';
    if (!str_starts_with($outDir, '/')) {
        $outDir = getcwd() . '/' . $outDir;
    }
    if (!is_dir($outDir . '/raw') && !mkdir($outDir . '/raw', 0777, true) && !is_dir($outDir . '/raw')) {
        throw new RuntimeException("cannot create output directory {$outDir}");
    }

    $dbMaxConnections = null;
    if (in_array('db', $options['scenarios'], true)) {
        $dsn = getenv('BENCH_DB_DSN');
        if (!is_string($dsn) || $dsn === '') {
            throw new RuntimeException('BENCH_DB_DSN is required for the db scenario');
        }
        $user = getenv('BENCH_DB_USER');
        $password = getenv('BENCH_DB_PASSWORD');
        $dbMaxConnections = asyncBenchDbMaxConnections(
            $dsn,
            is_string($user) && $user !== '' ? $user : null,
            is_string($password) && $password !== '' ? $password : null,
        );
        $poolBudget = (int) $options['workers'] * (int) $options['poolMax'];
        if ($dbMaxConnections !== null && $poolBudget > $dbMaxConnections) {
            throw new RuntimeException(
                "workers * pool-max = {$options['workers']} * {$options['poolMax']} = {$poolBudget} exceeds "
                . "database max_connections={$dbMaxConnections}; lower --pool-max or raise max_connections",
            );
        }
    }

    $tmpRoot = sys_get_temp_dir() . '/stride-async-bench-' . getmypid() . '-' . bin2hex(random_bytes(3));
    if (!mkdir($tmpRoot, 0777, true) && !is_dir($tmpRoot)) {
        throw new RuntimeException("cannot create fixture directory {$tmpRoot}");
    }
    register_shutdown_function(static function () use ($tmpRoot): void {
        asyncBenchRemoveTree($tmpRoot);
    });

    $fixtureRoot = $tmpRoot . '/app';
    asyncBenchCreateFixture($repo, $fixtureRoot);
    asyncBenchCompileFixture($fixtureRoot);
    echo "fixture ready at {$fixtureRoot}\n";

    $durationSeconds = asyncBenchSeconds($options['duration']);
    $warmupSeconds = asyncBenchSeconds($options['warmup']);
    $latencyMs = (int) $options['latencyMs'];

    $data = [
        'date' => $date,
        'options' => [
            'engines' => $options['engines'],
            'scenarios' => $options['scenarios'],
            'concurrency' => $options['concurrency'],
            'latency_ms' => $latencyMs,
            'duration' => $options['duration'],
            'warmup' => $options['warmup'],
            'runs' => $options['runs'],
            'workers' => $options['workers'],
            'pool_max' => $options['poolMax'],
        ],
        'environment' => [
            'php_version' => PHP_VERSION,
            'php_zts' => (bool) PHP_ZTS,
            'swoole_version' => extension_loaded('swoole') ? (string) phpversion('swoole') : null,
            'cpus' => (int) trim((string) shell_exec('nproc 2>/dev/null')),
            'database_driver' => str_starts_with((string) (getenv('BENCH_DB_DSN') ?: ''), 'pgsql:') ? 'pgsql' : 'mysql',
            'db_max_connections' => $dbMaxConnections,
            'redis' => (string) (getenv('BENCH_REDIS_HOST') ?: '127.0.0.1') . ':' . (string) (getenv('BENCH_REDIS_PORT') ?: '6379'),
        ],
        'results' => [],
        'runtime_probes' => [],
        'server_exits' => [],
        'failures' => [],
    ];

    $failures = [];
    foreach ($options['engines'] as $engine) {
        foreach ($options['scenarios'] as $scenario) {
            echo "== {$engine} / {$scenario} ==\n";
            $runDir = $tmpRoot . '/run-' . $engine . '-' . $scenario . '-' . bin2hex(random_bytes(2));
            $server = asyncBenchStartServer($engine, $fixtureRoot, $repo, $options, $runDir);
            try {
                asyncBenchWaitReady($server['url'], $server['processes'], $runDir);
                $probe = asyncBenchVerifyRuntime($server['url'], $engine);
                $data['runtime_probes'][$engine] = $probe;
                asyncBenchVerifyScenario($server['url'], $scenario, $latencyMs);
                $pssReady = asyncBenchPssKiB($server['root_pids']);

                $path = match ($scenario) {
                    'sim' => '/sim?ms=' . $latencyMs,
                    'db' => '/db?ms=' . $latencyMs,
                    'redis' => '/redis?ms=' . $latencyMs,
                };
                $url = $server['url'] . $path;

                foreach ($options['concurrency'] as $concurrency) {
                    echo "  c={$concurrency} warmup ";
                    $warm = asyncBenchLoad($url, $concurrency, $warmupSeconds, $server['root_pids']);
                    echo sprintf("%d req (%.1f%% err)\n", $warm['requests'], $warm['error_rate_percent']);
                    $runs = [];
                    $peakPss = max($pssReady, (int) $warm['pss_peak_kib']);
                    for ($run = 1; $run <= $options['runs']; $run++) {
                        $result = asyncBenchLoad($url, $concurrency, $durationSeconds, $server['root_pids']);
                        $runs[] = $result;
                        $peakPss = max($peakPss, (int) $result['pss_peak_kib']);
                        $rawName = sprintf('%s-%s-c%d-r%d.json', $engine, $scenario, $concurrency, $run);
                        asyncBenchWriteFile(
                            $outDir . '/raw/' . $rawName,
                            json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
                        );
                    }
                    $aggregate = asyncBenchAggregateRuns($runs);
                    $aggregate['pss_ready_kib'] = $pssReady;
                    $aggregate['pss_peak_kib'] = $peakPss;
                    $data['results'][$engine][$scenario][(string) $concurrency] = $aggregate;
                    echo sprintf(
                        "  c=%d: %s req/s, median/p50 %.2f ms, p95 %.2f ms, p99 %.2f ms, errors %.2f%%, PSS peak %s MiB\n",
                        $concurrency,
                        number_format((float) $aggregate['rps'], 1),
                        (float) $aggregate['median_ms'],
                        (float) $aggregate['p95_ms'],
                        (float) $aggregate['p99_ms'],
                        (float) $aggregate['error_rate_percent'],
                        asyncBenchMiB((int) $aggregate['pss_peak_kib']),
                    );
                    if ((float) $aggregate['error_rate_percent'] > 0.0) {
                        $failures[] = "{$engine}/{$scenario}/c{$concurrency}: {$aggregate['error_rate_percent']}% errors";
                    }
                }
            } finally {
                $exits = asyncBenchStopServer($server);
                $data['server_exits'][$engine . '/' . $scenario] = $exits;
                foreach ($exits as $index => $exit) {
                    if ($exit !== 0) {
                        $failures[] = "{$engine}/{$scenario}: server process {$index} exited with {$exit}";
                    }
                }
            }
        }
    }

    $data['failures'] = $failures;
    asyncBenchWriteFile(
        $outDir . '/summary.json',
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
    );
    $report = asyncBenchRenderReport($data);
    asyncBenchWriteFile($outDir . '/report.md', $report);
    $datedReport = dirname($outDir) . '/' . basename($outDir) . '-bench.md';
    asyncBenchWriteFile($datedReport, $report);
    echo "\nwrote {$outDir}/summary.json\nwrote {$datedReport}\n";

    if ($failures !== []) {
        foreach ($failures as $failure) {
            fwrite(STDERR, "failure: {$failure}\n");
        }

        return 1;
    }

    return 0;
}

if (!defined('ASYNC_BENCH_LIB')) {
    try {
        exit(asyncBenchMain($argv ?? []));
    } catch (Throwable $error) {
        fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");
        exit(1);
    }
}
