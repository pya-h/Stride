# Stride examples

Runnable apps that show how the framework is used. Each example is its own project root
with `config/app.php`, `app/` sources and a `composer.json` PSR-4 mapping. Composer is not
required: without `vendor/autoload.php` the framework falls back to its own autoloader.

| Example | What it shows |
|---|---|
| [`hello/`](hello/) | The smallest complete app: one module, one controller, static and typed dynamic routes, query parameters with defaults. |
| [`env/`](env/) | `stride env:gen`: generated typed accessors from `.env`, wired into config and a controller. |
| [`tasks/`](tasks/) | A multi-module REST API: interface binding, DTO validation with enums, `#[Throws]`, `#[Returns]` shapes, middleware, named routes (derived or `#[Name]`) + `Urls::to()`, a request-scoped provider, `#[Cache]`. |
| [`testing/`](testing/) | A small app with a plain-PHP `TestClient` suite: status codes, JSON shapes, validation errors, `HEAD`, `OPTIONS`. |
| [`streaming/`](streaming/) | Streaming responses, SSE, streamed files and conditional GET/`ETag`. |
| [`lifecycle/`](lifecycle/) | Request-scoped providers, `RequestLifecycle`, scoped route middleware, global CORS, `#[Version]` and `#[Deprecated]`. |
| [`lazy/`](lazy/) | `providers.auto_lazy`: an expensive provider built on first use instead of at boot. |
| [`database/`](database/) | Optional `stride/db` package (PDO, SQLite): lazy connection wired through DI, no core dep. |
| [`orm/`](orm/) | Optional `stride/orm` package: entities, generated typed client, relations and migrations (SQLite). |
| [`cache/`](cache/) | Optional `stride/cache` package: in-memory `ArrayCache` wired through DI. |
| [`log/`](log/) | Optional `stride/log` package: PSR-3 `ErrorLogLogger` wired through DI. |
| [`contract-first/`](contract-first/) | Optional `stride/contract-first`: OpenAPI contract to generated DTO/controller scaffolds, then `contract:verify`. |
| [`http-client/`](http-client/) | Optional `stride/http-client`: OpenAPI to generated PHP and TypeScript clients (fetch/axios modes). |
| [`queue/`](queue/) | Optional `stride/queue`: compiled typed job metadata, handler DI, retries and the PDO queue driver. |
| [`async/`](async/) | Optional `stride/async`: Option B transparent async I/O (`DatabaseFactory`), cooperative `Async::sleep()`, `all()`/`map()`/`timeout()`, `TaskGroup`, `Semaphore` and `Channel`. |
| [`fiber/`](fiber/) | Optional `stride/async-fiber`: Swoole-free Fiber HTTP server, cooperative concurrency and bounded fan-out without a database dependency. |
| [`threads/`](threads/) | Compile-time validated `#[ParallelTask]`, transferable `readonly` DTOs and multi-core `ProcessThreadPool` (with CLI speedup demo and backend capability overview). |

The async examples demonstrate **I/O concurrency**: Swoole can run multiple
coroutines per worker, while the Fiber server currently runs one event-loop
worker. The threads example demonstrates **task parallelism** using NTS
processes; `ThreadPool` is a shared contract and does not mean every backend is
an OS thread. See [`packages/async/README.md`](../packages/async/README.md) for
runtime selection, backend requirements and trade-offs, and
[`docs/EXAMPLES.md`](../docs/EXAMPLES.md) for detailed patterns and current
benchmark caveats.

Build and check any example with the repository CLI:

```bash
php bin/stride build --root examples/hello
php bin/stride check --root examples/tasks
php bin/stride routes --root examples/tasks
```

Serve one with the PHP built-in server (the front controller acts as the router):

```bash
php -S 127.0.0.1:8080 examples/hello/public/index.php
```

Every example has its own `README.md` with its routes and commands.
