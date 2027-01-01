# stride/async-fiber

Optional Amp/Revolt Fiber runtime and HTTP server for Stride. This package is
isolated from `stride/framework`; applications that do not install it keep the
same synchronous behavior and dependencies.

## Status

The initial M6 runtime/server implementation is in progress. `FiberRuntime`
provides concurrent `Async::all()`, `race()`, bounded `map()`, `timeout()`,
`spawn()`, cooperative sleep, context inheritance, and LIFO defers.
`FiberServerRuntime` provides concurrent HTTP/1.1 and HTTP/2 request handling,
request-body limits, streaming responses, and signal-driven shutdown.

The async MySQL, PostgreSQL, and Redis protocol adapters are not implemented
yet. Until they are available, the automatic database and Redis factories
reject those blocking I/O paths under `FiberRuntime`; this is intentional to
avoid silently stalling the event loop. Direct construction of `PdoDatabase`
is guarded too. Other blocking I/O inside a Fiber request remains the
application's responsibility.

## Installation

```sh
composer require stride/async-fiber
```

In the Stride monorepo, the source is under `packages/async-fiber/`; register
the package through the project's Composer path-repository workflow when
developing it independently.

The core Fiber server needs PHP 8.3+, `amphp/amp`, `amphp/http-server`,
`revolt/event-loop`, and `psr/log`. No Swoole extension is required.

## Selecting the runtime

```sh
php bin/stride serve --runtime=fiber
```

`--runtime=auto` considers Swoole/OpenSwoole, the native Stride extension, and
then this optional Fiber runtime. The Fiber server currently supports one
worker, no task workers, and no `max_requests` / `max_rss_bytes` recycling.
These unsupported options fail explicitly instead of being ignored.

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

Those clients remain suggestions until Stride adapters implement the
`Stride\Db\Database` and `Stride\Cache\Cache` contracts and pass real-server
parity tests. Install only the protocol driver matching the database/cache
actually used by the application.
