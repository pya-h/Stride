# stride/async-fiber

Optional Amp/Revolt Fiber runtime and HTTP server for Stride. This package is
isolated from `stride/framework`; applications that do not install it keep the
same synchronous behavior and dependencies.

## Status

The M6 runtime, server, protocol adapters, and integration/parity coverage are
implemented. `FiberRuntime` provides concurrent `Async::all()`, `race()`,
bounded `map()`, `timeout()`, `spawn()`, cooperative sleep, context inheritance,
and LIFO defers. `FiberServerRuntime` provides concurrent HTTP/1.1 and HTTP/2
request handling, request-body limits, streaming responses, and signal-driven
shutdown.

Optional Amp protocol adapters implement Stride's `Database` contract for
MySQL and PostgreSQL, and its `Cache` contract for Redis. The automatic
factories select these adapters under `FiberRuntime`; SQLite, PDO options, and
unsupported DSN options fail explicitly rather than falling back to blocking
I/O. Direct construction of `PdoDatabase` and `RedisCache` remains guarded
under this runtime. Other blocking I/O inside a Fiber request remains the
application's responsibility.

## Installation

```sh
composer require stride/async-fiber
```

Install only the drivers used by the application:

```sh
composer require amphp/mysql        # MySQL Database
composer require amphp/postgres     # PostgreSQL Database; needs ext-pgsql or pecl/pq
composer require amphp/redis        # Redis Cache
```

The matching Stride contract package must also be installed when using an
adapter (`stride/db` for SQL, `stride/cache` for Redis).

In the Stride monorepo, the source is under `packages/async-fiber/`; register
the package through the project's Composer path-repository workflow when
developing it independently.

The core Fiber server needs PHP 8.3+, `amphp/amp`, `amphp/byte-stream`,
`amphp/http-server`, `amphp/socket`, `revolt/event-loop`, and `psr/log`. No
Swoole extension is required.

## Selecting the runtime

```sh
php bin/stride serve --runtime=fiber
```

`--runtime=auto` considers Swoole/OpenSwoole, the native Stride extension, and
then this optional Fiber runtime. The Fiber server currently supports one
worker, no task workers, and no `max_requests` / `max_rss_bytes` recycling.
These unsupported options fail explicitly instead of being ignored.
The listener enables TCP_NODELAY to avoid delayed small-response latency.

Use Amp/Revolt-compatible non-blocking clients from request handlers. Standard
PDO, phpredis, filesystem calls, and arbitrary blocking PHP/C extensions still
block the event loop.

## Optional protocol clients

- `amphp/mysql` implements MySQL over its own PHP wire protocol and does not
  require PDO or `ext-mysqli`.
- `amphp/postgres` implements PostgreSQL asynchronously, but requires either
  `ext-pgsql` or `pecl/pq`; it is not extensionless by itself.
- `amphp/redis` uses an asynchronous Redis protocol client and does not require
  phpredis.

Those clients remain suggestions in Composer metadata. Use ordinary Stride
configuration; the adapters preserve the existing SQL and cache APIs:

```php
return [
    'database' => [
        'default' => 'app',
        'connections' => [
            'app' => [
                'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=app;charset=utf8mb4',
                'username' => 'app',
                'password' => getenv('DB_PASSWORD'),
            ],
        ],
        'pool' => ['max' => 16, 'idle_timeout_seconds' => 60],
    ],
    'cache' => [
        'driver' => 'redis',
        'host' => '127.0.0.1',
        'port' => 6379,
        'database' => 0,
        'prefix' => 'stride:',
    ],
];
```

PostgreSQL accepts `pgsql:host=127.0.0.1;port=5432;dbname=app;sslmode=prefer`.
Both SQL adapters accept positional `?` placeholders and named placeholders:

```php
$user = $database->fetchOne(
    'SELECT id, email FROM users WHERE id = :id OR invited_by = :id',
    ['id' => $id],
);
$database->transaction(function (Database $database): void {
    $database->execute('UPDATE accounts SET balance = balance - ? WHERE id = ?', [10, 1]);
    $database->execute('UPDATE accounts SET balance = balance + ? WHERE id = ?', [10, 2]);
});
```

Transactions pin one Amp SQL connection to the current Fiber and reject
nested transactions, matching the existing Stride database contract. A child
Fiber does not inherit the transaction connection. `connection()` is
intentionally unavailable because exposing a raw PDO socket would violate the
non-blocking and pooled-connection guarantees. PostgreSQL insert IDs are read
with `LASTVAL()` on the same transaction connection; as with PDO's
`lastInsertId()`, the insert must advance a sequence.

The async database DSN support is intentionally narrower than PDO: MySQL
accepts `host`, `port`, `dbname`, `charset`, or `unix_socket`; PostgreSQL
accepts `host`, `port`, `dbname`, `sslmode`, or `application_name`. Driver
options are not ignored; unsupported DSN entries and PDO `options` produce
configuration errors. SQL pool `max` and `idle_timeout_seconds` are supported;
minimum warm connections, borrow timeout, and maximum connection lifetime
settings are not currently configurable for Amp SQL pools.

Redis preserves the existing `stride:` prefix, serialized values, TTL
semantics, and prefix-scoped `clear()`. Redis cache values containing objects
or resources are rejected, as with the synchronous Redis adapter.

The async I/O benchmark includes the Fiber server. It currently supports one
worker; Composer autoload containing `stride/async-fiber` and the selected Amp
client packages must be loaded by the benchmark worker:

```sh
BENCH_FIBER_AUTOLOAD=/path/to/vendor/autoload.php \
BENCH_DB_DSN='mysql:host=127.0.0.1;port=3306;dbname=app' \
BENCH_DB_USER=app BENCH_DB_PASSWORD=... \
php bench/async.php --engines=fiber --workers=1 --scenarios=sim,db,redis
```

On PHP 8.4.28 NTS, a one-worker FPM/Swoole/Fiber sweep at concurrency 64 and
50 ms simulated/MySQL waits measured 1,197 req/s for Fiber simulated waits and
150 req/s for Fiber MySQL, close to the corresponding Swoole results (1,205
and 159 req/s). Fiber Redis measured 607 req/s versus 635 for Swoole; its p95
latency and peak PSS were higher at this concurrency. These are local,
wait-heavy measurements rather than general capacity promises; the Redis
`BLPOP` timeout rounds to about 100 ms in this fixture, and SQL pool capacity
is eight connections. Full percentiles, memory, FPM baselines, and methodology:
[`bench/results/2027-01-01-fiber-async-bench.md`](../../bench/results/2027-01-01-fiber-async-bench.md).
