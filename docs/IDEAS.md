# Stride — big ideas for after 1.0

This file collects **large, opinionated feature ideas** that fit Stride's
premise: move work to build time, keep the runtime small, and make optional
features pay-per-use. None of these are shipped or promised. Items that are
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

**Problem.** Queues are the most common reason teams reach for Laravel or
Symfony. Stride currently has nothing.

**Idea.** `stride/queue` with job classes, compile-time payload contracts and
pluggable drivers: database, Redis, SQS and a synchronous in-memory driver for
tests. Jobs are plain classes with a `handle()` method; the compiler validates
serialisation shape and retry policy.

**Shape.**

```php
#[Job(tries: 3, backoff: [1, 5, 30], queue: 'mail')]
final readonly class SendWelcomeEmail
{
    public function __construct(public int $userId) {}
    public function handle(Mailer $mailer): void { /* … */ }
}
```

`queue:work` runs under FPM-adjacent CLI workers or the native worker. The
compiler rejects unserialisable properties (resources, closures) and
unregistered handlers.

**Hard parts.** Serialisation of typed DTOs/enums/datetimes, graceful shutdown,
visibility timeouts, idempotency, and a driver contract that is honest about
at-least-once delivery.

**Size:** L. **Why it matters:** turns Stride from "API core" into a plausible
default for small product backends.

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

**Problem.** Worker mode is experimental and client-bound in benchmarks. It
needs operational features before anyone should run it in production.

**Idea.** A production worker with:

- Graceful shutdown and in-flight request draining on SIGTERM.
- Worker lifecycle hooks (`onBoot`, `onRequest`, `onShutdown`) with strict
  "no request state in singletons" checks.
- Health/readiness endpoints, max-request recycling to bound memory, and
  structured access logs.
- Backpressure and connection limits exposed as config.
- A `stride serve --check` mode that validates the app is worker-safe
  (no request-scoped state reachable from a singleton).

**Hard parts.** PHP request isolation inside a long-lived process, opcache
interaction, signal handling across SAPI boundaries, and proving memory
stability under load.

**Size:** L. **Why it matters:** worker mode is Stride's answer to
RoadRunner/Hyperf, but only if it is boring to operate.

---

## 9. Streaming-first response toolkit

**Problem.** SSE and file streaming exist, but NDJSON, chunked CSV export,
server-driven pagination and backpressure-aware generators are still manual.

**Idea.** A small streaming toolkit:

- `Response::ndjson(iterable)` and `Response::csv(iterable, headers)`.
- Backpressure-aware `stream()` with flush policy and client-disconnect
  detection.
- Streaming validation: reject non-streamable return types at compile time.
- OpenAPI extensions for streaming endpoints.
- Worker-mode support for long-lived streams with a per-worker stream budget.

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
