# Stride — big ideas for after 1.0

This file collects **large, opinionated feature ideas** that fit Stride's
premise: move work to build time, keep the runtime small, and make optional
features pay-per-use. The numbered ideas below are proposals or partial
implementations as their status says; the implemented async capability is
summarized separately. Items that are
small, concrete gaps in current packages are tracked separately; this file
is for ideas that would change the shape of the framework, a package or the
deployment model.

Each idea lists the problem, the proposed shape, what makes it hard, and a
rough size. "Size" means implementation effort, not value: **S** ≈ days,
**M** ≈ weeks, **L** ≈ months, **XL** ≈ a multi-quarter project.

Guiding constraints for everything below:

- Core `stride/framework` stays zero-runtime-dependency, PHP `^8.3`.
- No runtime reflection outside `src/Compiler`; metadata is extracted at build.
- Optional capabilities live in separate `packages/` and add only `suggest`
  entries to core.
- Native code stays optional and benchmark-gated. PHP remains a complete
  implementation.
- A feature must either remove work from the request path or unlock a class of
  applications that the current core cannot serve well.

## Implemented adjacent capability: async I/O and parallel tasks

Stride now has an optional `stride/async` package for Swoole/OpenSwoole
coroutine serving, structured concurrency, bounded connection pools, pooled
PDO/Redis adapters, and an async HTTP transport. The core stays synchronous by
default: FPM and sync CLI use the existing direct-style APIs and do not allocate
async pools. On Swoole/OpenSwoole, the same APIs select pooled, hook-aware
drivers; the separate Fiber runtime uses Amp protocol adapters when the
matching optional clients are installed. This keeps the feature opt-in at
deployment time instead of coloring every service method with promises.

The package also provides `SwooleTaskPool` for task-worker processes and
`ParallelThreadPool` for true PHP OS threads on a ZTS build with
`ext-parallel`. Core `ProcessThreadPool` works on supported NTS Unix systems,
and the optional Rust `NativePool` handles its explicitly supported native
workloads without executing Zend callbacks on worker threads. These backends
are not interchangeable: their availability, serialization boundaries,
blocking-I/O behavior and optimal workloads differ.

**Measured scope.** The 2027-01-01 I/O experiment reports the result of a
50 ms wait at client concurrency 64: with four Swoole workers, pooled MySQL
reached 1,207 req/s (p95 60.83 ms) and PostgreSQL reached 1,191 req/s
(p95 65.10 ms); PHP-FPM in the same harness reached 77.5 and 72.7 req/s,
respectively, with p95 latency above 830 ms. These are client-bound,
single-machine wait-overlap observations, not production capacity promises.
The subsequent 2027-01-02 simulated 50 ms timer run measured Swoole at
1,214 req/s (p95 60.59 ms), versus 78.3 req/s for FPM and 71.4 req/s for the
synchronous native worker at the same client concurrency. It isolates timer
wait overlap; it is not another database result. A separate NTS CPU workload
measured 16 × 25,000 SHA-256 tasks at 287.1 ms inline, 108.2 ms through an
eight-worker `ProcessThreadPool`, and 145.7 ms through an eight-worker
`SwooleTaskPool`. These benchmark effects are specific to their workload,
host, worker count and process-tree memory footprint. Raw reports and caveats
are linked from `docs/bench/COMPARISON.md`.

**Limits still matter.** SQLite file operations and unhooked extensions block
the Swoole worker thread; async does not accelerate CPU-bound request handlers.
Swoole workers are long-lived and require request-state isolation and
post-fork resource initialization. Fiber is a separate one-worker Amp/Revolt
runtime; blocking PDO/filesystem calls do not become asynchronous there.
`ext-parallel` requires ZTS; native Rust workers must never call Zend from
another OS thread. The native HTTP worker now multiplexes sockets and streams
response bodies incrementally, but each PHP callback is serial per worker;
it has no TLS and worker recycling closes keep-alive connections after the
current response rather than preserving them across a restart.

---

## 1. Incremental compiler with a persistent build graph

**Status: Implemented (first slice).** `stride build --incremental` now uses a
versioned content-addressed `.stride/graph.json` discovery cache. Unchanged PHP
source fragments are reused; changed, renamed and removed files invalidate
their entries. The remaining route-contribution/closure and `stride watch`
parts of the original proposal are not yet implemented.

**Problem.** `stride build` re-discovers and re-parses the whole project. That
is fine at 50 classes, annoying at 5,000, and it blocks editor-grade feedback.

**Idea.** Cache a content-addressed graph of files, tokens, class metadata,
route contributions and generated artifacts. Rebuild only the transitive
closure of changed files. Add `stride watch --incremental` that emits
diagnostics as files change and reuses unchanged route tables.

**Shape.**

- A `.stride/graph.json` (or SQLite) cache keyed by file path + content hash +
  compiler version + config hash.
- Per-file token extraction becomes a pure function; the metadata graph is
  merged from cached fragments.
- Diagnostics carry stable fingerprints so only changed ones are re-printed.
- `build --check` becomes "is the cached graph still valid and the artifact
  byte-identical?".

**Hard parts.** Correct invalidation when a class is renamed, when a binding
changes visibility, or when a generator output becomes an input to another
generator. Deterministic merge order is essential.

**Size:** M. **Why it matters:** makes large Stride apps feel instant and makes
CI incremental without a separate build server.

---

## 2. Compile-time typed HTTP client for other services

**Status: Implemented (first slice).** The optional `stride/http-client` package
provides `http-client:generate` for OpenAPI 3.1 documents. It emits typed PHP
methods, DTOs and a generated transport boundary; authentication and custom
transports are supplied by the application. Advanced schemas and
compiler-checked mirrored DTO compatibility remain future work.

TypeScript fetch and Axios emitters are now available through
`--target ts --mode fetch|axios`; fetch is the default TypeScript mode. PHP
remains the default target for compatibility. Unsupported target/mode values
and advanced schema constructs are reported instead of silently downgraded.

**Problem.** Stride makes the server side typed, then PHP teams hand-write
Guzzle/PSR-18 clients with array shapes and runtime validation at the boundary.

**Idea.** Generate a typed client from an OpenAPI 3.1 document (including the
one Stride emits) or from a shared DTO package. The generated client exposes
methods with native parameter/return types, DTO hydration and compiler-checked
error mappings.

**Shape.**

```php
$users = $stride->users;                 // generated typed client
$user  = $users->show(42);               // UserDto, not array
$users->create(new CreateUserDto(...));  // compile-time shape
```

- Generator hook reads a local OpenAPI file or a `#[RemoteService]` config.
- Emits plain PHP: request builders, URI templates, DTO hydrators and
  exception classes. No runtime reflection, no spec parsing at request time.
- Compiler checks that a DTO mirrored on both sides stays compatible.

**Hard parts.** OpenAPI coverage (oneOf/anyOf, discriminators, nullable
semantics), version skew, authentication injection, and avoiding a dependency
on a PSR-18 implementation in core.

**Size:** L. **Why it matters:** closes the "typed inside, untyped outside"
gap and makes Stride a good citizen in a service mesh.

---

## 3. Contract-first API mode

**Status: Implemented.** The optional
`stride/contract-first` package provides `contract:generate` and
`contract:verify` for OpenAPI JSON documents and YAML when an available YAML
runtime or the package fallback parser can read it. It generates
DTO/controller/module scaffolds, preserves existing generated files on rerun,
and verifies normalized routes, operations, parameters, JSON request/response
schemas and declared response statuses. Unsupported or ambiguous schema
constructs should be reported explicitly rather than treated as equivalent.

**Problem.** Today attributes are the source of truth and OpenAPI is an
output. Teams that already have an API contract cannot start from it.

**Idea.** Add an optional `contract` provider that treats an OpenAPI document
as the source of truth, then generates (or verifies) controllers, DTOs, route
tables and tests. Two modes:

1. **Generate:** scaffold typed DTOs/controllers from the contract; the
   developer fills in handlers.
2. **Verify:** keep hand-written code and make `stride check` fail when the
   implementation drifts from the contract.

**Shape.** `stride contract:generate api/openapi.yaml --out app/Api` and
`stride contract:verify`. Verification maps routes, request bodies, response
schemas and status codes to the compiled graph.

**Hard parts.** Round-tripping nullable/optional fields, examples, security
schemes and vendor extensions. Verification must be precise enough to be
useful without being so strict that formatting differences fail CI.

**Size:** L. **Why it matters:** contract-first is how many platform teams
work; meeting them where they are broadens adoption.

---

## 4. First-class event bus and CQRS primitives

**Status: Implemented in core.** Compile-time discovered event listeners,
typed command/query handlers, exact-class generated wiring, priority ordering,
middleware, stoppable events, transactional database outbox storage, retries,
poison-message handling and an optional Redis Streams broker adapter are
implemented. The in-process path has no runtime reflection or discovery scan;
only configured middleware introduces per-dispatch pipeline allocations.

**Deferred.** Concrete AMQP/RabbitMQ and Amazon SQS adapters are deferred
until verified broker runtimes and production semantics are available. The
future implementation plan and installation guide are in
`.stuff/future/event-broker-adapters.md`. Redis Streams is the implemented
external broker adapter.

**Problem.** Stride has no events. Real apps either call services directly or
bolt on a third-party dispatcher, losing compile-time wiring.

**Idea.** A small, typed event bus with three transports:

- **In-process (default):** generated listeners, no runtime reflection.
- **Database outbox:** events written in the same transaction as state changes;
  a worker drains them.
- **External broker adapter (optional package):** Redis Streams implemented;
  AMQP and SQS deferred.

**Shape.**

```php
#[Event]
final readonly class UserCreated { public function __construct(public int $id) {} }

#[Listener(UserCreated::class)]
final class SendWelcomeEmail { public function __invoke(UserCreated $event): void {} }
```

The compiler knows the listener graph and orders in-process listeners.
The outbox adds a database-backed `stride_outbox` table and an `events:work`
command. AMQP and SQS adapters remain future optional packages.

**Hard parts.** Exactly-once vs at-least-once semantics, ordering, retries,
poison messages, and keeping the in-process path allocation-free.

**Size:** L. **Why it matters:** events are the missing architectural layer
between "controller calls service" and a full message-broker stack.

---

## 5. Typed queue package with build-time job metadata

**Status: implemented in `packages/queue` for database and in-memory drivers.
Redis and SQS adapters remain deferred.**

**Problem.** Durable background work needs reliable persistence, bounded retries
and the same typed application services used by synchronous code, without
adding queue work to the HTTP request path unless the application dispatches it.

**Implementation.** `stride/queue` provides immutable job classes, compile-time
payload metadata, the `Queue` producer API, a `QueueDriver` extension point, a
PDO-backed database driver and an in-memory driver for deterministic tests. The
metadata generator validates job shape, retry policy and worker-scoped
`handle()` dependencies during `stride build`. Workers resolve dependencies
from the already-compiled Stride application graph; no second container or
request-scoped services are created.

```php
use Stride\Queue\Attributes\Job;

#[Job(tries: 3, backoff: [1, 5, 30], queue: 'mail')]
final readonly class SendWelcomeEmail
{
    public function __construct(public int $userId) {}

    public function handle(Mailer $mailer): void
    {
        $mailer->sendWelcome($this->userId);
    }
}
```

Add `Stride\Queue\Compiler\QueueMetadataGenerator` to `generators` and
`Stride\Queue\Cli\QueueCommandProvider` to `cli.providers`. Bind
`QueueDriver::class` to `DatabaseQueueDriver::class` in a module, install the
queue table with `stride queue:install`, and build before workers start:

```bash
stride build
stride queue:install
stride queue:work --queue mail
```

Payloads use JSON, never PHP `serialize()` or `unserialize()`. Required public
readonly constructor-promoted fields may be scalars, JSON-safe arrays, backed
enums, `DateTimeImmutable`, or recursively nested final readonly DTOs. Array
contents are checked at dispatch because PHP's `array` type carries no element
schema. Jobs must be final readonly classes with no parent class; their
`handle()` method must be public, non-static and return `void`. Dependencies
must be registered worker-scoped services or bindings. Queue delivery is
**at least once**: a crash after a side effect but before ack can repeat that
side effect. Use idempotency keys and transactions/outbox patterns where
needed. Visibility leases should exceed expected job runtime; lease renewal is
not implemented. The PDO queue uses worker PHP clocks for epoch timestamps, so
multi-host deployments must keep clocks synchronized.

The database driver stores ready, reserved and failed rows in
`stride_queue_jobs`; exhausted jobs remain there with attempt count and last
error. `--once`, `--max-jobs`, `--sleep` and `--lease` bound worker behavior.
The in-memory driver is process-local and intended for tests; it does not
provide durable cross-process delivery.

Queue dispatch adds JSON encoding and one database insert only where an
application explicitly dispatches a job; unrelated HTTP requests are unchanged.
Workers poll outside request handling, with a one-second default idle sleep.
The database reservation path is correctness-oriented and has not been
throughput-benchmarked, so measure with the target database, payload size and
worker concurrency before production sizing. The Rust HTTP transport path is
unchanged.

The compiled job class and payload fields form the queue schema. Keep job class
names, constructor field names and field types compatible until pending messages
have drained; payload versioning and upcasters are not implemented. An
incompatible deployment makes old payloads fail hydration and eventually enter
the failed state.

**Deferred adapters.** Redis is not installed in the verified development
runtime, and no SQS client or cloud semantics are configured. The driver
contract leaves room for them, but adding unverified adapters would overstate
visibility, retry, redrive and acknowledgement guarantees. The native Rust
engine remains the HTTP transport; queue jobs run in PHP CLI workers so their
PHP handlers and compiled DI services execute normally.

**Hard parts.** Typed serialization, graceful shutdown, visibility timeouts,
idempotency, and a driver contract that is honest about at-least-once delivery
remain operational concerns even with compile-time metadata.

**Size:** L. **Why it matters:** turns Stride from "API core" into a plausible
default for small product backends.

---

## 5-2. Service scheduling with `#[Every]`

**Status: implemented for a dedicated PHP CLI worker, with optional database
coordination and durable run history.**
`#[Every]` methods are compile-time validated and emitted into the generated
application, then invoked through the existing worker-scoped provider graph by
`stride schedule:work`. Duration and calendar expressions, timezone selection,
run context, serial execution and graceful stop handling are implemented.
`stride/db` adds durable attempts, opt-in retries, and per-schedule MySQL or
PostgreSQL session advisory locks. SQLite remains host-local. Missed-run replay,
configurable shutdown grace, and hosting scheduled PHP methods from the Rust
HTTP loop remain deferred; see `docs/SCHEDULING.md` for guarantees and limits.

**Problem.** A framework should be able to run periodic application work
without making every job a shell command, an external cron entry or a separate
object graph. Scheduled work still needs the application's real services,
configuration, ORM/database bindings and provider state, just like a NestJS
`@Cron` method.

**Idea.** Add a first-class, compiled scheduling primitive with a small
`#[Every]` attribute on methods of ordinary provider/service classes:

```php
#[Provider]
final class CleanupService
{
    public function __construct(
        private AuditRepository $audit,
        private CleanupConfig $config,
    ) {}

    #[Every('15m')]
    public function purgeExpiredAudits(): void
    {
        $this->audit->deleteExpired($this->config->retentionDays);
    }

    #[Every('00:00:00')]
    public function dailySummary(): void
    {
        // invoked at local midnight on the configured scheduler timezone
    }
}
```

The attribute is metadata on the application method. The compiler discovers
the schedule, validates the expression and method signature, and registers the
job in the compiled schedule graph. At runtime the scheduler resolves and invokes
the existing provider instance through normal dependency injection. It must not
instantiate a second service graph or call the method as an unrelated static
function. Request-scoped providers cannot be scheduled directly, because they
are not valid for process-lifetime work; the build should reject that with a
clear diagnostic and suggest a singleton provider plus an explicit request or
unit-of-work boundary.

The normal execution model is a dedicated schedule worker:

```bash
stride schedule:work
```

FPM request workers must never start their own scheduler, since that would
create one timer per request worker and cause duplicate runs. Multiple
schedule-worker processes can use the optional database store for per-schedule
session locks and persistent attempts. A scheduler that only sees "cron" as a
shell concern is not enough: scheduler state, provider resolution and invocation
belong to the framework runtime.

### Duration grammar

The simple duration form is:

```text
{}w{}d{}h{}m{}s{}ms
```

At least one component must be present. Components are additive and are parsed
from largest to smallest:

```text
1s       every second
2w       every two weeks
1h2m     every hour and two minutes, or 62 minutes
1d12h    every 36 hours
500ms    every 500 milliseconds
1m30s    every 90 seconds
```

Suggested validation rules:

- Components are unsigned integers; fractional durations are rejected.
- `w`, `d`, `h`, `m`, `s` and `ms` are case-sensitive and lowercase.
- Components appear once and in `w,d,h,m,s,ms` order.
- `0`-only durations such as `0s` are invalid.
- Numeric overflow is rejected rather than silently normalized.
- Millisecond precision is optional in the first implementation; if the
  scheduler/timer cannot support it accurately, reject it explicitly instead
  of rounding unpredictably.

For `Every('1h')`, the first invocation should occur one interval after the
schedule worker's start or a documented clock-aligned anchor, never before the
worker has completed boot and dependency resolution. A fixed interval should
use a monotonic timer where possible, and a calendar schedule should use wall
clock time plus a configured timezone. The latter is necessary for DST changes
and for 00:00 schedules.

### Calendar grammar

The calendar form is:

```text
[Year/Month/Day] [HH:MM:SS]
```

Both the date and clock fields are optional, but a bare `*` or an omitted
clock may not become a hidden special case. The practical forms are:

```text
00:00:00       every day at midnight
2:*:0          every day at 02:00:00, 02:01:00, ... 02:59:00
15:10:*        every day during minute 15:10, one run per second
*/*/1          every second on the first day of every month
*/*/31         every second on the 31st of months that have 31 days
*/*/1 0:*:0    every minute during 00:00:00-00:59:00 on the first day
               of every month
```

The date fields are year, month and day; the clock fields are hour, minute and
second. A `*` means every value in that field. Numeric fields mean exact values.
The slash in the date is a field separator, not a step operator. Therefore
`*/1/*` is not the intended way to say "every month"; use `*/*/*` or omit the
date part when all dates are wanted. This avoids the cron-like step ambiguity
and keeps the grammar predictable.

The implementation should accept the exact forms only:

- `HH:MM:SS`, with date omitted.
- `Y/M/D`, with clock omitted; omitted clock is treated as `*:*:*`, meaning
  every second for matching dates.
- `Y/M/D HH:MM:SS`, with both date and clock.

Specific date-only schedules must use the normal calendar semantics. For
example, `*/*/31` matches only months containing 31 days; February and 30-day
months do not produce a run. Invalid calendar combinations such as month 13,
day 32, hour 24 or minute 60 must fail at compile time. A year, when supplied,
should be a four-digit exact year; there is no requirement for ranges or steps
in this version.

The examples `2:*:0` and `15:10:*` are deliberately different: a wildcard
minute produces a run each minute, while a wildcard second produces a run each
second. A specific time such as `00:00:00` is already a complete schedule and
does not require a leading `*` or a separate start expression.

### Safety and data-race policy

Implemented safety behavior:

- **Serial execution per worker.** A single worker never runs two handlers at
  once. A slow handler blocks later due work; missed interval ticks are skipped,
  not accumulated in an unbounded pending queue.
- **Same-host singleton guard.** A non-blocking file lock prevents a second
  worker using the same application root on that host. It is not a
  cross-host lease and is not treated as one.
- **Optional cross-host coordination.** The `stride/db` PDO store uses
  per-schedule session advisory locks on MySQL/PostgreSQL. SQLite and the local
  scheduler mode remain single-host only.
- **Stable schedule identity.** The compiled schedule ID is based on provider
  class and method, not a mutable source line number.
- **Persistent run context and retries.** Database mode records the scheduled
  occurrence, attempt count and final status. Retries are opt-in, use stable
  run IDs and require idempotent handlers; local mode logs failures and
  continues without durable history.
- **Shutdown behaviour.** SIGINT/SIGTERM stop new ticks and allow the current
  synchronous handler to finish when `ext-pcntl` is available. There is no
  configurable grace period; forced termination can interrupt work.
- **Clock/timezone validation.** Calendar timezone configuration accepts named
  timezone identifiers and records the selected timezone in run context.

**Deferred safety capabilities.** The database lock is a session advisory lock,
not a time-bounded lease or exactly-once guarantee. A lost database connection
can release the lock while a handler is still running; application effects
must remain idempotent. There is no missed-run replay or configurable shutdown
grace. Rust native-loop integration is deferred because invoking PHP handlers
on its synchronous request loop would block requests, while invoking Zend from
another Rust thread is unsafe.

Developers still own application-level correctness. The framework cannot make
every database operation safe:

- Mutating the same row or aggregate concurrently requires database locks,
  optimistic version checks or a single-writer workflow.
- Work that is safe to retry needs an idempotency key or stable deduplication
  key. An at-least-once scheduler can still execute a handler twice.
- Mutable singleton fields should be avoided for request/run state. Provider
  state shared by scheduled and request code must be concurrency-safe.
- External side effects such as email, payment or third-party writes need their
  own idempotency or deduplication boundary.
- Long jobs need bounded transactions, progress checkpoints and explicit
  cancellation boundaries.
- A future distributed lock would protect only the scheduler's entry point; it
  would not automatically serialize writes inside the handler.

### Hard parts

- Process lifetime and PHP-FPM separation; a scheduler must not start in every
  request worker.
- Multiple application instances and lock behavior during database/network
  failures.
- DST, leap years, timezone changes and "31st of the month" semantics.
- Millisecond precision and timer drift.
- Catching up missed runs after downtime without flooding the application.
- Overlap policies, cancellation and configurable shutdown grace.
- Native hosting that invokes the same PHP provider graph on Zend's calling
  thread without blocking requests, including timer and shutdown integration.

**Size:** M/L. **Why it matters:** periodic application work becomes a
framework primitive with compile-time validation, normal DI/provider behavior
and operational semantics instead of a collection of fragile shell cron entries.

---

## 6. Auth and session package with a compiled policy graph

**Problem.** Auth is the other big reason teams pick a full-stack framework.
Hand-rolled JWT checks are easy to get subtly wrong.

**Idea.** `stride/auth` with:

- Pluggable authenticators: bearer token, session cookie, API key, mTLS header.
- `#[Auth]` / `#[Can('users.update', User::class)]` attributes compiled into
  guards and OpenAPI security schemes.
- A policy graph resolved at build time: which roles/permissions guard which
  routes, with conflicts reported by `stride check`.
- Session storage adapters (cookie, file, Redis) and CSRF for cookie mode.

**Shape.** Guards remain middleware; policies are ordinary classes. The
compiler generates the "who can reach this route" table and can emit it as
documentation.

**Hard parts.** Permission models differ wildly (RBAC, ABAC, row-level), token
rotation, clock skew, and not inventing a policy language that is worse than
plain PHP.

**Size:** L. **Why it matters:** removes a recurring reason to leave the
framework, without forcing a heavy identity system into core.

---

## 7. Multi-tenancy as a compiler-visible concern

**Problem.** SaaS teams add tenant filters by hand and inevitably miss one
query. Cross-tenant leaks are the worst class of bug.

**Idea.** Make tenant scope explicit in the graph:

- `#[TenantScoped]` on entities/repositories and `#[TenantFrom('header:x-tenant')]`
  on a provider.
- The ORM compiler adds the tenant predicate to every generated query and
  rejects raw access to a tenant-scoped table outside a scoped context.
- Migrations can run per schema/database for hard isolation.
- A debug command `stride tenant:audit` lists unscoped access paths.

**Shape.** Tenant context is request-scoped and injected; repositories receive
it automatically. Escape hatches require an explicit `withoutTenantScope()`
that is easy to grep in review.

**Hard parts.** Relations across tenants, background jobs, admin bypass,
per-tenant connections, and performance of an extra predicate/index.

**Size:** XL. **Why it matters:** multi-tenancy is a product-level feature that
frameworks usually leave entirely to the app.

---

## 8. Native worker as a first-class deployment target

**Current state.** The optional native worker is implemented behind the Stride
extension. It boots the app once per worker, polls multiple HTTP/1.1 sockets in
Rust, incrementally writes streamed response bodies, supports graceful
SIGTERM/SIGINT shutdown and post-fork lifecycle hooks, and can recycle workers
with `max_requests` or Linux `max_rss_bytes`. The PHP handler remains serial
inside each worker; socket multiplexing is not coroutine execution. Existing
loopback throughput captures are client-bound and do not establish production
capacity.

**Remaining problem.** The runtime still needs a complete operational and
security story before it should be treated as a general-purpose production
server: TLS must be terminated by a proxy, observability and health/readiness
conventions are limited, there is no preflight worker-safety checker, and
recycling intentionally closes keep-alive connections after the in-flight
response.

**Idea.** A production worker with:

- A documented graceful-drain contract that distinguishes stopping acceptance,
  finishing active responses, keep-alive closure and forced shutdown deadlines.
- Optional structured access logs with request IDs, status, duration and bytes,
  while keeping credentials and request bodies out of logs by default.
- Explicit connection/backpressure limits and observable saturation behavior.
- A `stride serve --check` mode that validates known worker-safety constraints
  (without claiming static analysis can prove arbitrary user code safe).
- Health/readiness integration guidance that composes with a reverse proxy or
  orchestrator without reserving a framework-owned route.

**Hard parts.** PHP request isolation inside a long-lived process, opcache
interaction, signal handling, slow-client fairness, reverse-proxy trust
boundaries, and proving memory stability under sustained load. A health check
must not accidentally report ready before post-fork providers have initialized.

**Size:** L. **Why it matters:** worker mode is Stride's answer to
RoadRunner/Hyperf, but only if it is boring to operate.

---

## 9. Streaming-first response toolkit

**Problem.** `Response::stream()`, `streamFile()` and `sse()` exist, and the
native worker writes their chunks incrementally. NDJSON, chunked CSV export,
server-driven pagination and a portable backpressure-aware generator contract
are still manual or SAPI-dependent.

**Idea.** A small streaming toolkit:

- `Response::ndjson(iterable)` and `Response::csv(iterable, headers)`.
- Backpressure-aware `stream()` with flush policy and client-disconnect
  detection.
- Streaming validation: reject non-streamable return types at compile time.
- OpenAPI extensions for streaming endpoints.
- Worker-mode support for long-lived streams with a per-worker stream budget.

The transport's incremental writes are not yet a full backpressure guarantee:
slow-client cancellation, fairness, stream budgets and equivalent flush behavior
across FPM, Swoole and Fiber need explicit contracts and tests.

**Hard parts.** Output buffering across SAPIs, disconnect detection without
extra extensions, and fair scheduling when one stream is slow.

**Size:** M. **Why it matters:** exports, feeds and AI-style token streams are
increasingly common API shapes.

---

## 10. Edge and FrankenPHP deployment adapters

**Problem.** Stride's artifact is portable PHP, but bootstrap is tied to
`Application::run()` and FPM conventions.

**Idea.** Thin adapters for alternate runtimes:

- **FrankenPHP worker mode:** reuse the worker lifecycle with Caddy.
- **AWS Lambda / Bref:** a handler that boots the compiled artifact once per
  container.
- **RoadRunner:** a PSR-7 worker adapter.
- **Static export for read-only APIs:** precompute responses for cacheable
  routes and ship them to a CDN/edge function.

**Hard parts.** Each runtime has its own lifecycle, superglobals and streaming
semantics. Adapters must not leak into core or add runtime dependencies there.

**Size:** M per adapter. **Why it matters:** deployment flexibility without
changing the app model.

---

## 11. Compile-time observability contracts

**Problem.** Metrics and tracing are usually added after the fact, with string
keys that drift and no check that every route is covered.

**Idea.** Declare observability intent in attributes and compile it:

- `#[Metric('users.created')]` on handlers/services.
- `#[Trace]` on controllers/middleware with span naming rules.
- Generated OpenAPI/telemetry docs and a `stride observe:audit` command that
  lists routes without metrics, traces or structured logs.
- OpenTelemetry exporter as an optional package; no-op by default.

**Hard parts.** Keeping the no-op path free, avoiding high-cardinality labels,
and not baking vendor SDKs into core.

**Size:** M. **Why it matters.** Makes production readiness a compile-time
property instead of a code-review hope.

---

## 12. Schema-aware test data and contract fixtures

**Problem.** Tests hand-build arrays that drift from DTOs and database schemas.

**Idea.** Generate typed factories and fixtures from the compiled graph:

- `stride make:factory User` produces a typed factory with sensible defaults
  from column types, enums, nullability and FKs.
- `TestClient` can seed a transaction-scoped database and roll it back.
- Golden response fixtures are generated from response contracts, so a DTO
  change fails a test with a readable diff.
- A `stride test:contract` mode replays OpenAPI examples against handlers.

**Hard parts.** Determinism, relation graphs/cycles, and not turning tests into
snapshot soup.

**Size:** M. **Why it matters:** the compiler already knows the shapes; using
that knowledge in tests is nearly free.

---

## 13. Database schema evolution beyond create/add

**Problem.** `orm:generate-migration` intentionally supports only new tables
and columns. Type changes, drops, indexes and data backfills are hand-written.

**Idea.** A conservative but useful diff engine:

- Rename detection via explicit `#[Column(previousName: '…')]` hints rather
  than guessing.
- Index/unique/FK add/drop generation with per-dialect SQL.
- Two-phase destructive changes: expand → backfill → contract, with generated
  warnings instead of silent drops.
- `orm:diff --check` in CI to fail when entities and migrations drift.
- Optional data migrations written as typed PHP classes with batched iteration.

**Hard parts.** Dialect differences, lock behaviour, rollback safety, and the
fact that automatic destructive migrations are a footgun.

**Size:** L. **Why it matters:** schema drift is inevitable; the framework
should make the safe path the easy path.

---

## 14. Package registry and capability manifest

**Problem.** Stride packages are just Composer packages. There is no way to
know whether a package is compiler-aware, worker-safe, or adds runtime
dependencies to core.

**Idea.** A small manifest (`stride.json`) that declares:

- Compiler/generator hooks provided.
- CLI providers registered.
- Runtime dependency footprint (must be zero for core-compatible packages).
- Worker-safety and request-scope declarations.
- Minimum Stride/PHP versions.

`stride doctor` and `stride build` read the manifest, warn on incompatible
combinations, and print the effective capability set. A curated index can be a
static JSON file at first.

**Hard parts.** Adoption, version ranges, and avoiding a central authority
while still giving useful guarantees.

**Size:** M. **Why it matters:** an ecosystem needs contracts, not just
packages.

---

## 15. Typed GraphQL and RPC adapters (pick one, not both)

**Problem.** Some teams need GraphQL or gRPC/protobuf at the edge, but Stride
is REST/JSON-centric.

**Idea.** An optional adapter that maps the compiled graph to another protocol:

- **GraphQL:** schema generated from DTOs/response contracts; resolvers are
  controller methods; N+1 detection via the ORM's batched loader.
- **RPC:** protobuf/gRPC gateway generated from DTOs, with the same validation
  and error mapping.

**Hard parts.** GraphQL nullability and resolver context; protobuf type mapping
and streaming. Doing both well is a distraction; choose based on demand.

**Size:** XL. **Why it matters:** protocol flexibility without a second app
model, but only worth it if users ask loudly.

---

## 16. Native hot reload and state handoff

**Problem.** Worker mode currently restarts to pick up code. That is fine for
deploys, not for development or long-lived stateful services.

**Idea.** A supervisor that:

- Watches source, builds incrementally, and hands new requests to fresh
  workers while draining old ones.
- Supports zero-downtime config/secret reload.
- Optionally snapshots warm caches (compiled routes, metadata) to shared memory
  so new workers skip cold start.

**Hard parts.** PHP cannot hot-swap classes safely; the only honest model is
process rotation. Shared-memory snapshots need careful versioning.

**Size:** L. **Why it matters:** makes the native runtime pleasant to operate,
not just fast in a benchmark.

---

## 17. A "boring" compatibility and deprecation policy

**Problem.** Frameworks earn trust by not breaking users. Stride is new and
moving quickly; that is a risk for adoption.

**Idea.** Make compatibility a first-class artifact:

- A machine-readable `UPGRADE.json` of deprecations and removals.
- `stride upgrade:check` that scans code and reports only the changes that
  affect this app.
- Semver guarantees per package, with a documented "compile-time API" vs
  "internal API" split.
- Golden tests that compile the previous two minor versions' example apps
  against `main`.

**Hard parts.** Discipline more than code; requires maintainers to say no.

**Size:** S–M. **Why it matters:** trust compounds. This is cheap compared
with the cost of a broken upgrade.

---

## 18. Generated admin/read model (optional, separate package)

**Problem.** Teams need a quick internal read-only UI for support and ops.
Building one is repetitive and often bypasses API contracts.

**Idea.** `stride/admin` generates a server-rendered, read-only admin from the
ORM metadata and response contracts: list/detail views, filters, pagination,
audit log. No editing by default; explicit actions are opt-in and permission
checked.

**Hard parts.** UI scope creep, auth integration, and not competing with real
admin frameworks. Keep it read-only and small.

**Size:** L. **Why it matters:** a safe operational surface without adding a
second framework.

---

## 19. Compile-time cost budgets

**Problem.** Performance regressions are easy to introduce and hard to notice
until production. Microbenchmarks exist, but app-level budgets do not.

**Idea.** Let an app declare budgets in config:

```php
'budgets' => [
    'boot_us' => 150,
    'static_route_ns' => 400,
    'artifact_kb' => 250,
    'boot_allocations' => 2000,
],
```

`stride bench:budget` measures the compiled app (boot, route match, one
request, artifact size) and fails CI when a budget is exceeded. Results are
stored as JSON for trend tracking.

**Hard parts.** Noise floors on shared CI, meaningful allocation measurement,
and avoiding flaky gates. Use medians and generous defaults; treat budgets as
ratchets, not absolute truth.

**Size:** S–M. **Why it matters:** makes "pay only when used" enforceable.

---

## 20. Documentation as a compiled artifact

**Problem.** Docs drift from code. Stride already emits OpenAPI and route
tables; it could emit the rest of the developer surface too.

**Idea.** `stride docs` generates a static site from the compiled graph:

- Route reference with inferred bindings and middleware.
- DI graph, boot order and request scope.
- DTO/validation reference and error catalogue.
- Migration/schema reference from the ORM metadata.
- Versioned per artifact hash so docs always match the deployed build.

**Hard parts.** Presentation quality, not data: generated docs are often
unreadable. Treat templates as a product.

**Size:** M. **Why it matters:** the compiler already knows the truth; showing
it is mostly presentation work and removes a class of stale documentation.

---

## Sequencing suggestion

If several of these are pursued, the highest-leverage order is:

1. **Incremental compiler** and **compile-time cost budgets** — they make every
   later change cheaper and safer.
2. **Queue** and **events/outbox** — they unlock real applications and share
   infrastructure (serialisation, retries, workers).
3. **Auth** — the remaining common reason to choose a full-stack framework.
4. **Native worker hardening** — turn an experiment into an option.
5. **Typed HTTP client** and **contract-first mode** — strengthen the API story.
6. Everything else based on user demand, not curiosity.

The anti-goal is to become a kitchen-sink framework. Each addition must keep
the core path small, keep optional packages optional, and preserve the ability
to ship a plain-PHP artifact with no runtime dependencies.
