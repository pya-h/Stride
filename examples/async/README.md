# Async (Option B)

Demonstrates Stride's **Option B** transparent async design using `stride/async` and
`stride/db`. Controllers and database code use direct-style return types with zero
`Promise` / `->await()` coloring:

- On **PHP-FPM / sync CLI / `php -S`**: `Stride\Db\DatabaseFactory::create()` returns
  `PdoDatabase` and `Async::all()` / `TaskGroup` execute sequentially without coroutine
  scheduling or async-client setup.
- On **Swoole / OpenSwoole (`stride serve --runtime=swoole`)**: `Application::serveModule()`
  boots the app post-fork after activating `SwooleRuntime`, so `DatabaseFactory::create()`
  returns `PooledPdoDatabase` automatically and `Async::all()` / `Async::map()` /
  `TaskGroup` run concurrently in coroutines.

| Method | Path | Description |
|---|---|---|
| GET | `/runtime` | active async state, coroutine id, `driverName()`, backing DB class and `Context` / `Async::defer()` |
| GET | `/fanout` | `Async::all()` and bounded `Async::map(..., concurrency: 3)` inside `Async::timeout()` |
| GET | `/workflow` | structured concurrency with `TaskGroup::run()`, `Semaphore`, `Channel` and `CancellationToken` |
| GET | `/notes` | direct-style `Database::fetchAll()` |
| POST | `/notes` | direct-style `Database::transaction()` + `insert()` |

## Build and run

```bash
php bin/stride build --root examples/async
php bin/stride check --root examples/async
```

Sync mode (no extensions required):

```bash
php -S 127.0.0.1:8080 examples/async/public/index.php
```

Async coroutine mode (requires `ext-swoole` or `ext-openswoole`):

```bash
php bin/stride serve --root examples/async --runtime=swoole --workers=4 --task-workers=2
```

## Smoke requests

```bash
curl http://127.0.0.1:8080/runtime
curl http://127.0.0.1:8080/fanout
curl http://127.0.0.1:8080/workflow
curl -X POST http://127.0.0.1:8080/notes -H 'content-type: application/json' -d '{"body":"hello async"}'
curl http://127.0.0.1:8080/notes
```

> **SQLite caveat:** SQLite uses local file I/O and remains blocking even under
> `SWOOLE_HOOK_ALL`. For high-concurrency async production workloads, swap the DSN to
> `mysql:` or `pgsql:`, or offload heavy SQLite work via `SwooleTaskPool`.
>
> For a minimal Fiber server example without a database dependency, see the
> [Fiber example](../fiber/README.md).
