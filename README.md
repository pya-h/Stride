# Stride

Stride is a compiled PHP framework with a NestJS-like model: modules, controllers,
providers and DTOs, with dependencies and route parameters inferred at compile time.
The first shippable version is the PHP engine: AOT compilation produces a plain-PHP
artifact that the PHP router serves, with no runtime reflection, no Composer runtime
dependency, and no route-count ceiling.

The native router (Rust, in `ext/`) is implemented as an optional extension and every
native piece is benchmark-gated. The optional native HTTP worker uses a poll-based
Rust HTTP/1.1 loop, chunked request decoding, incremental response streaming, and post-fork PHP workers;
PHP callbacks remain serial within each worker for Zend safety. FPM remains the
default. Optional Swoole/OpenSwoole and Amp/Revolt Fiber runtimes provide coroutine
concurrency for I/O-bound handlers.

## Requirements

- PHP 8.3 or newer.
- Composer is recommended but not required. The framework ships a PSR-4 fallback
  autoloader (`src/autoload.php`). The plain-PHP test runner (`php tests/run.php`)
  and the benchmark runner (`php bench/run.php`) also work without it.
- Dev tooling (PHPUnit, PHPStan, php-cs-fixer) is declared in `composer.json` and runs
  in CI after `composer install`.

## Quickstart

Build the bundled skeleton app:

```bash
php bin/stride build --root skeleton
php bin/stride check --root skeleton
php bin/stride dev --root skeleton
```

`dev` builds the app and serves it with `php -S`. The skeleton also has
`skeleton/public/index.php` and `skeleton/server.php` for manual serving.

Smaller, focused apps live in [`examples/`](examples/): `hello` (the smallest complete
app), `tasks` (a multi-module REST API), `testing` (a `TestClient` suite), `streaming`
(SSE, streams and conditional GET), `lifecycle` (request scope, scoped middleware, CORS)
`lazy` (deferred providers), `database` (optional `stride/db` package), `orm`
(optional `stride/orm` package: entities + generated client), `cache`
(optional `stride/cache` package), `log` (optional `stride/log` package) and
`queue` (optional `stride/queue` package: compiled typed jobs and a PDO worker),
`async` (Swoole coroutine runtime + pooled I/O), `fiber` (Amp/Revolt coroutine
runtime), and `threads` (process/task/thread parallel backends). See
[`examples/README.md`](examples/README.md).

## CLI

| Command | Purpose |
|---|---|
| `stride build` | Compile the app graph and write the artifact |
| `stride build --check` | Fail if the artifact is stale |
| `stride check` | Compile in memory and print all diagnostics |
| `stride routes` | List routes, methods, params, bindings, middleware and source |
| `stride routes --json` | Machine-readable route table |
| `stride graph --boot` | Construction order, lazy edges and request scope |
| `stride why <class>` | Registration, injection sites and boot position for a class |
| `stride new <dir>` | Scaffold a project from the bundled skeleton |
| `stride dev` | Build and serve with `php -S`, rebuilding on source changes |
| `stride serve` | Serve with an optional native, Swoole/OpenSwoole, or Fiber runtime |
| `stride openapi` | Emit a deterministic OpenAPI 3.1 document from the graph |
| `stride env:gen` | Generate typed env accessors from `.env` (`--path`, `--out`, `--check`, `--array`) |
| `stride config:dump` | Print resolved config as dot paths with sensitive keys masked (`--json` for JSON) |
| `stride doctor` | PHP version, opcache, artifact, permissions and env-key audit |
| `stride events:work [limit]` | Process one database-outbox batch through the generated event bus (requires `stride/db`) |
| `stride queue:install` | Create the optional database queue table and ready-job index |
| `stride queue:work` | Run queued jobs (`--queue`, `--once`, `--max-jobs`, `--sleep`, `--lease`) |
| `stride schedule:install` | Create the optional scheduler run-history and retry tables (requires `stride/db`) |
| `stride schedule:work` | Run compiled `#[Every]` methods in a dedicated PHP CLI process |

Run `stride --help` for the full option list, including `--engine php|auto|native`.

## What is implemented (1.0, PHP engine)

- **AOT compilation**: class discovery by scanning configured PSR-4 paths, metadata
  extraction with `token_get_all`, dependency graph inference, compile-time checks,
  and code generation into `var/cache/stride/{app.php,routes.json,manifest.php,preload.php}`.
  Reflection is used only in `src/Compiler`, never at runtime.
- **NestJS-style model**: `Module`, `Controller`, `Provider`, `Middleware`,
  `ExceptionHandler`, DTOs and attributes: `Get`, `Post`, `Put`, `Patch`, `Delete`,
  `Body`, `Query`, `Header`, `Provider`, `Every`, `Optional`, `Returns`, `Throws`,
  `Name`, `Version`, `Cache`, `Deprecated`. `Response` is a deprecated alias for
  `Returns`.
- **DI inference**: constructor graph, single-implementation binding inference,
  explicit `bindings:` winning, request-scoped providers (injectable as handler
  parameters, memoized per request), lazy providers, module imports/exports, and
  module-visibility checks (an unexported provider cannot be injected from another
  module). Provider classes reachable from controllers, middleware, binding
  implementations, exports and exception handlers are registered automatically;
  unused discovered classes are never registered.
- **Routes**: the route grammar subset (`{id:int}`, `{id?}`, `{id:int=1}`), static
  paths beat dynamic ones, optional parameters fall back to defaults, and conflicting
  shapes (same method and same parameter shape) are rejected. The router is a static
  path map plus a radix tree with NUL-prefixed internal keys, so matching is flat up to
  5,000 routes; a combined PCRE pattern fails near ~1,600 routes and is not used.
- **Validation**: DTOs with native types, defaults, nullability, enums, and the
  `Email`, `Regex`, `In`, `Nullable`, `Min`, `Max`, `MinLength`, `MaxLength` rule
  attributes. Rules must match the property type (compiler-checked).
- **Responses and errors**: `#[Returns(status, Shape::class, contentType: ...)]` contract
  checks against the declared return type; a handler that returns a DTO gets an
  inferred 200 JSON contract with that DTO's shape; `#[Returns(201)]` with a DTO
  return keeps the inferred shape; bodyless statuses (204/205/304) must not declare a
  shape or return a body; `#[Throws(Class::class, status)]` maps exceptions to status
  and error code; unknown exceptions become a generic 500 (with details in debug).
  `#[Response]` is a deprecated alias.
- **Middleware**: global and route middleware pipelines (cached per route); each layer
  must implement `MiddlewareInterface`. Pipeless `Filter` middleware was measured and
  rejected for 1.0.
- **Events and CQRS**: compile-time discovered `#[Event]` / `#[Listener]`,
  `#[Command]` / `#[CommandHandler]` and `#[Query]` / `#[QueryHandler]` wiring.
  Exact-class generated maps provide direct in-process dispatch with priority
  ordering and opt-in middleware. `stride/db` adds transactional outbox storage,
  retries, poison handling and `events:work`; Redis Streams publication is
  available through the optional broker adapter.
- **Typed queues (optional `stride/queue`)**: compile-time job payload and
  handler checks, JSON-safe scalar/enum/datetime/DTO payloads, a PDO database
  driver, an in-memory test driver, bounded retry/backoff, leases and persistent
  failed-message records. Redis and SQS adapters are not included yet.
- **Service scheduling**: compile-time validated `#[Every]` duration and
  calendar schedules invoke worker-scoped providers through the generated app
  graph. `stride schedule:work` runs serially with monotonic interval timers,
  timezone-aware calendar matching and `ScheduleRunContext`. The optional
  `stride/db` adds per-schedule advisory locks (MySQL/PostgreSQL), durable run
  history and opt-in retries; SQLite remains host-local. Missed-run replay,
  configurable shutdown grace and hosting scheduled PHP methods from the Rust
  HTTP loop are not included yet.
- **Async I/O and structured concurrency (optional `stride/async`)**: Swoole or
  OpenSwoole can serve the same direct-style handlers as coroutine workers,
  with bounded pooled PDO/Redis resources, async HTTP transport and `Async::all()`,
  `race()`, `map()` and `timeout()`. FPM and the synchronous runtimes remain
  synchronous and do not pay for these pools.
- **Extensionless Fiber runtime (optional `stride/async-fiber`)**: Amp/Revolt
  provides an alternative async HTTP server and concurrency primitives without
  Swoole. Optional Amp protocol adapters provide MySQL/PostgreSQL database and
  Redis cache access; unsupported PDO/DSN settings and direct blocking PDO or
  Redis use are rejected explicitly under Fiber.
- **Parallel tasks**: compile-time validated `#[ParallelTask]` jobs can run in
  the NTS process pool, Swoole task workers, true PHP threads via ZTS +
  `ext-parallel`, or the optional Rust `NativePool`. These backends have
  different payload and deployment constraints; choose from the examples and
  benchmark the workload on the target host.

### Events and CQRS usage

```php
#[Event]
final readonly class UserCreated
{
    public function __construct(public int $id) {}
}

#[Listener(UserCreated::class, priority: 10)]
final class SendWelcomeEmail
{
    public function __invoke(UserCreated $event): void {}
}

#[Command]
final readonly class CreateUser
{
    public function __construct(public string $email) {}
}

#[CommandHandler(CreateUser::class)]
final class CreateUserHandler
{
    public function __invoke(CreateUser $command): int
    {
        return 42;
    }
}
```

Inject `Stride\Events\EventBus`, `CommandBus` or `QueryBus` into a controller or
provider. `publish()`, `dispatch()` and `ask()` use exact generated class maps;
the in-process path performs no reflection.

For transactional delivery, inject `Stride\Db\PdoOutboxStore` and
`Stride\Events\Outbox\OutboxPublisher`, then publish inside the database
transaction that changes state:

```php
$database->transaction(function (Database $db) use ($publisher, $event): void {
    $db->execute('INSERT INTO users (id) VALUES (?)', [$event->id]);
    $publisher->publish($event);
});
```

The database outbox stores JSON-serializable public event properties and uses
at-least-once delivery. `stride events:work [limit]` processes one batch through
the generated event bus; handlers must be idempotent. Failed messages retry with
exponential backoff and move to a failed state after the configured maximum.

Performance: direct in-process dispatch was measured at approximately 790 ns per
event with one listener on the development machine in this environment. The
request router and ordinary HTTP request path do not run event dispatch unless
application code publishes an event.
- **URLs, config**: `Urls::to()` with named routes (required and known parameters are
  compiler-checked against literal calls), typed `Config` with an `env()` loader. Route
  names default to `<controller prefix segments>.<handler>`; `#[Name]` overrides.
- **HTTP behavior**: 404, 405 with `Allow`, `HEAD` falls back to `GET`, `OPTIONS`
  returns 204 + `Allow`, and trailing slashes are strict (`/users/` is a 404, no
  redirect). The `http.max_body_bytes` limit is enforced in `handle()`, so the in-process
  test client sees it too.

## Optional packages

Core stays dependency-free. Opt-in packages live under `packages/` and are loaded only
when an app references their classes:

- `stride/db` — PDO database, portable schema builder and migrations.
- `stride/orm` — small ORM: entity attributes, typed repositories, a build-time generated client, relations and diff-generated migrations.
- `stride/cache` — `ArrayCache`, `FileCache`, `ApcuCache`, `RedisCache`.
- `stride/log` — PSR-3 `Logger` with `ErrorLogLogger`, `StreamLogger`, `JsonLogger`.
- `stride/async` — optional Swoole/OpenSwoole runtime, structured concurrency,
  pooled I/O and a shared task-pool contract for process, Swoole-task and ZTS
  `ext-parallel` backends; the native extension adds its Rust pool.
- `stride/async-fiber` — optional Amp/Revolt runtime and HTTP server with
  optional async MySQL/PostgreSQL and Redis protocol adapters.

See each package README for install, config and wiring.

## Documentation

- **[The Stride Book](docs/book/index.html)** — a progressive tutorial from
  first application through persistence, background work, async runtimes and
  production boundaries. Open `docs/book/index.html` in a browser.
- **[The Stride guide](docs/guide/index.html)** — a complete, self-contained
  HTML walkthrough: quickstart, core concepts, optional packages, async runtimes,
  parallel tasks, the native engine and measured benchmarks. Open the file in a browser.
- [`docs/EXAMPLES.md`](docs/EXAMPLES.md) — code-first examples.
- [`docs/SCHEDULING.md`](docs/SCHEDULING.md) — scheduled provider methods,
  expression grammar, timezone behavior and deployment safety.
- [`docs/IDEAS.md`](docs/IDEAS.md) — roadmap ideas and implemented adjacent capabilities.
- [`docs/bench/COMPARISON.md`](docs/bench/COMPARISON.md) — the measured-vs-modeled
  split for framework comparisons, with caveats.

Planning docs (design model, upgrade notes, remaining work, tasks, tiny idea
plans) are maintained privately and are not part of the repository.

## Testing

- `php tests/run.php` runs the plain-PHP suite (unit, compiler checks, integration,
  golden, scale). It needs no Composer.
- `phpunit.xml.dist` + `phpunit/StrideHarnessTest.php` bridge the plain-PHP runner to
  PHPUnit once dependencies are installed.
- `php bench/run.php` runs the microbenchmarks and writes `bench/results/`.

## Layout

```text
bin/stride            CLI
src/                 framework: Attributes, Compiler, Kernel, Http, Validation,
                     Config, Cli, Testing, Application
tests/               plain-PHP suite (unit, compiler, integration, golden, scale)
bench/               microbenchmark harness and results
skeleton/            example app
examples/            focused example apps (hello, tasks, testing, streaming,
                     lifecycle, lazy, database, cache, log, orm, async, fiber, threads)
packages/            optional packages (db, orm, cache, log, async, queue,
                     http-client, contract-first)
ext/                 Rust workspace: stride-core (router), stride-ext (PHP extension),
                     stride-http (worker HTTP/1.1 parser and loop)
docs/                guide/ (HTML guide), EXAMPLES.md, SCHEDULING.md, IDEAS.md,
                     book/ (HTML tutorial book), bench/COMPARISON.md
root config         phpunit.xml.dist, phpstan.neon, .php-cs-fixer.php, .github/
.stuff/              private planning notes (never committed)
```

## Benchmark summary

`bench/run.php` measures the in-process kernel: boot, routing, a few requests
(`/health`, `/users`, `/users/me`, `POST /users`, a 404, `OPTIONS`) and the bare
`Response::json` baseline, plus routing scale at 20/100/1,000/5,000 routes. All numbers
are measured on one machine (Intel i7-4720HQ, Linux, PHP 8.4.28 CLI, opcache disabled
for CLI), not modeled; raw output is in `bench/results/`. The fresh
[`kernel-2027-01-01.md`](bench/results/kernel-2027-01-01.md) run measured
`GET /health` at 2.943 µs and warm `Application::create()` at 102.5 µs. Static
matching stayed around 251–283 ns and dynamic matching around 1.35–1.42 µs from
20 through 5,000 routes. A router-only native comparison (`bench/engines.php`, extension required) shows
the native engine ~1.7× faster on dynamic matches and ~1.5× on misses, but ~2× slower on
static lookups at 5,000 routes, so it stays optional. Against Slim 4 on the same machine,
Stride is ~6× faster on a static request and ~4× on a dynamic one at 10 routes; at 5,000
routes Slim's dynamic match is ~40× slower (112.7 µs vs 2.73 µs). The per-size native sweep
(10/100/1,000/5,000 routes) is in `bench/results/engines-2026-12-14.md`, and the experimental
worker handled 100,000 sequential keep-alive loopback requests at ~24k req/s with no RSS
growth (`bench/results/worker-2026-12-14.md`; client-bound, see caveats there).

Real-HTTP benchmarks (`bench/real.php`, nginx + php-fpm, wrk, 3 rotated sweeps,
5 runs per scenario) were reanalyzed using the median of the three per-sweep
medians. On S0 (`GET /health`) the corrected center is 8,220 req/s for Stride
(sweep medians 7,436–8,669), vs plain PHP 11,132, Slim 4 5,249, Symfony 8.2
2,507 and Laravel 12 1,630. On S4 (one DB query) Stride is 6,680 req/s (6,278–
6,726), vs 7,289 / 4,199 / 2,225 / 1,406. These are exploratory single-machine
results from a dirty source snapshot, not portable performance guarantees.
`bench/results/2026-12-15-reanalysis.md` explains the corrected estimator and
the limits of the capture. The old best-of-three report is marked superseded;
its raw wrk output and original summary remain available for audit.

An independent async I/O experiment (`bench/async.php`, 2027-01-01) used PHP
8.4.28 NTS, Swoole 6.3.3, four server workers, 64-connection pools, and a
50 ms I/O wait at client concurrency 64. For the MySQL `SLEEP` scenario,
Swoole measured 1,207 req/s (p50 51.15 ms, p95 60.83 ms, 53.6 MiB peak PSS)
versus PHP-FPM's 77.5 req/s (p50 822.73 ms, p95 832.10 ms, 32.6 MiB PSS).
For PostgreSQL, the corresponding results were 1,191 req/s (p50 51.45 ms,
p95 65.10 ms, 44.4 MiB) versus 72.7 req/s (p50 876.43 ms, p95 889.92 ms,
34.8 MiB). These are single-machine, client-bound wait-overlap measurements,
not capacity claims; the pool and worker counts are part of the result. Full
methodology and the Redis/simulated cases are in
[`bench/results/2027-01-01-async-bench.md`](bench/results/2027-01-01-async-bench.md)
and [`bench/results/2027-01-01-async-pgsql-bench.md`](bench/results/2027-01-01-async-pgsql-bench.md).
CPU parallel measurements are recorded separately in the dated NTS and ZTS
thread reports; the workloads differ and should not be compared as if they were
the same benchmark.

A separate one-worker sweep now includes the Amp/Revolt Fiber runtime alongside
FPM and Swoole. At client concurrency 64, Fiber measured 1,197 req/s for the
simulated 50 ms wait, 150 req/s for MySQL `SLEEP`, and 607 req/s for the Redis
blocking wait; Swoole measured 1,205 / 159 / 635 req/s respectively. The Fiber
server matched the simulated-wait latency closely after enabling TCP_NODELAY;
database pool saturation and Redis's effective ~100 ms `BLPOP` timeout shape
the I/O results. This is a single-machine wait-overlap comparison, not a
general capacity claim. Full FPM/Swoole/Fiber percentiles, PSS, and methodology:
[`bench/results/2027-01-01-fiber-async-bench.md`](bench/results/2027-01-01-fiber-async-bench.md).

The latest three-sweep real-HTTP rerun measured S0 at 6,574 req/s for Stride
(plain PHP 8,577; Slim 4 4,128) and S4 at 4,888 req/s for Stride
(plain PHP 6,789; Slim 4 3,220). The initial short S2i Stride/Slim runs had
socket errors; their longer isolated retry passed with zero errors. A separate
50 ms simulated-wait run at concurrency 64 measured Swoole at 1,214 req/s
(p95 60.59 ms) versus FPM at 78.3 req/s (p95 827.19 ms). This demonstrates
wait overlap only, not database throughput or a portable capacity ratio.
Full reports, methodology and caveats are documented in
[`docs/bench/COMPARISON.md`](docs/bench/COMPARISON.md).

## Limitations (honest)

- The native router is implemented and parity-tested against the PHP router. CI builds
  prebuilt extensions for Linux/macOS × PHP 8.3/8.4/8.5 as workflow artifacts; building
  from source needs `php-config` and the PHP headers (see `ext/README.md`). Without the
  extension the `auto` engine falls back to PHP.
- The native HTTP worker is optional and has different deployment semantics from FPM:
  it multiplexes sockets in Rust, but executes PHP callbacks serially within each
  worker for Zend safety. Chunked request bodies and streamed responses are handled
  incrementally; duplicate request headers are joined with `, `; there is no TLS
  (terminate at a proxy); and in-memory singletons are per worker process because
  workers are forked. `--max-requests` and `--max-rss-bytes` recycle a worker between
  responses; `max_rss_bytes` is enforced by the native loop on Linux (`/proc/self/status`).
- The optional Swoole/OpenSwoole runtime is a separate long-lived coroutine
  deployment mode and requires its extension. SQLite file I/O and unhooked C
  extensions remain blocking in the worker; mutable singleton state must be
  safe across requests. True PHP OS threads require a ZTS build and
  `ext-parallel`; NTS deployments should use process/task pools or the Rust
  `NativePool`.
- Streaming (`Response::stream`/`streamFile`), SSE (`Response::sse`), conditional GET
  (`#[Cache(etag: true)]`), OpenAPI emission (`stride openapi`), auto-lazy providers,
  lazy interface proxies, CORS (`Stride\Packages\Cors`) and PSR-7/PSR-15 adapters
  (`Stride\Packages\Psr7`) are implemented in 1.x. `build --incremental` reuses
  unchanged source fragments, but full dependency-graph invalidation and `stride watch`
  remain future work; `cargo-fuzz` sign-off is also outstanding (fuzz-lite tests run
  in the suite).
- PHPUnit/PHPStan/php-cs-fixer require `composer install` (dev dependencies).
- The benchmark numbers are from one machine and are not portable.
