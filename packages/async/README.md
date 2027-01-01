# stride/async

Optional coroutine runtime, structured concurrency, pooled I/O, and thread pool
package for Stride. Implements **Option B** (runtime-switched transparent async):
your controllers, repositories, cache calls, and HTTP clients keep the exact same
direct-style return types on PHP-FPM, sync CLI, and Swoole/OpenSwoole coroutine
workers.

## Requirements

- PHP `^8.3`
- `stride/framework` `^1.0`
- `ext-swoole` **or** `ext-openswoole` for the coroutine HTTP server and non-blocking hooks (`SWOOLE_HOOK_ALL`)
- Optional `ext-parallel` (on a **ZTS** PHP build) for `ParallelThreadPool`

## Server usage

```bash
stride serve --runtime=swoole --workers=4 --task-workers=2 --max-coroutines=10000
```

Or in `config/app.php`:

```php
'server' => [
    'runtime' => 'auto', // swoole, then native, then fiber when available
    'task_workers' => 2,
    'max_coroutines' => 10_000,
    'max_requests' => 0,
    // Native worker only: recycle after a completed response once RSS >= this
    // limit (bytes); 0 = unlimited. Swoole uses max_requests instead.
    'max_rss_bytes' => 0,
],
```

The native worker's `max_requests` and `max_rss_bytes` recycle thresholds
finish the in-flight response (closing keep-alive connections) and exit `0`;
the multi-worker supervisor then forks a fresh worker in that slot. `stride
serve --max-rss-bytes=<n>` overrides the config value.

## Honest limitations

- **SQLite file I/O remains blocking** even with `SWOOLE_HOOK_ALL`. Use MySQL/PostgreSQL for non-blocking database coroutines, or offload SQLite work to `SwooleTaskPool`.
- **Unhooked C extensions** block the hosting coroutine worker thread until they return.
- **`ext-parallel` requires ZTS PHP**. Standard NTS PHP builds should use `SwooleTaskPool`, `ProcessThreadPool`, or the Rust `NativePool`.
- Coroutine concurrency overlaps supported waits; it does not make CPU-bound PHP
  callbacks execute in parallel. Swoole coroutines run on a worker's event loop,
  and the native HTTP worker also runs PHP callbacks serially per worker.
- `ProcessThreadPool` is process-based (PCNTL), despite the shared `ThreadPool`
  API name. It is the portable NTS choice on supported Unix systems; it does not
  share mutable PHP memory with its child processes.
- `stride/async-fiber` provides an optional Amp/Revolt Fiber runtime and HTTP
  server without requiring Swoole. With the corresponding optional Amp clients
  installed, its MySQL/PostgreSQL `Database` and Redis `Cache` adapters preserve
  Stride's direct-style contracts. PDO and the blocking Redis cache factory fail
  explicitly under Fiber rather than blocking its event loop. PostgreSQL support
  still requires `ext-pgsql` or `pecl/pq`; see `packages/async-fiber/README.md`
  for setup and limits.
- **Session-bound advisory locks** (`PdoScheduleStore::$lockDatabase`) must stay on a dedicated non-pooled `PdoDatabase`.

## Choosing concurrency or parallelism

These execution models solve different problems. Prefer asynchronous I/O when
requests spend most of their time waiting on supported sockets. Use a task pool
for independent CPU-heavy or blocking work that can cross a serialization
boundary.

| Option | What overlaps or executes elsewhere | Best fit | Important costs/limits |
|---|---|---|---|
| Swoole/OpenSwoole coroutines | Many request coroutines share each worker event loop; hooked I/O can yield | I/O-heavy HTTP, MySQL/PostgreSQL and Redis work | Extension and long-lived-worker discipline; blocking calls stall the worker |
| Amp/Revolt Fibers | Fibers cooperatively yield through supported async clients | Portable async I/O without Swoole | Optional Amp clients; blocking PDO/filesystem calls are not made asynchronous |
| `ProcessThreadPool` | Tasks execute in separate PHP processes | CPU work on supported NTS Unix deployments | Process startup/IPC and serializable task inputs/outputs |
| `SwooleTaskPool` | Tasks execute in configured Swoole task-worker processes | Work already deployed in a Swoole server | Swoole-specific lifecycle and task-worker configuration |
| `ParallelThreadPool` | Tasks execute on PHP OS threads | CPU work where ZTS + `ext-parallel` is available | ZTS deployment and thread-transfer constraints |
| Rust `NativePool` | Supported native operations execute in Rust workers | Native operations such as hashing that do not call PHP | Narrow native API; cannot run arbitrary PHP callbacks |

The annotated examples under [`examples/threads/`](../../examples/threads/)
show task declaration, DTO boundaries, and backend selection. The Fiber example
is under [`examples/fiber/`](../../examples/fiber/).
