# Stride — framework comparison (measured + modeled)

**Status:** corrected reanalysis of the 2026-12-15 real-HTTP capture first; the modeled tables below are the original 2026-12-12 design estimate, kept as historical context.

**Update:** Stride's M1 PHP MVP, M2 native core and M3 worker are now implemented, and the
benchmark harness has produced measured results under `bench/results/` (see
`engines-2026-12-14.md`, `worker-2026-12-14.md` and `etag-2026-12-14.md`). Statements below
that describe Stride as unimplemented or projected are the original design estimate.

### Measured real-HTTP results (2026-12-15)

The modeled tables further down are the original design estimate. The M5 harness
(`php bench/real.php`) captured real HTTP traffic — nginx + php-fpm
(8 static workers, opcache on, JIT off), `wrk` (4 threads, 50 connections,
2s warmup + 5 runs x 2s per scenario), the same scenarios and a seeded SQLite
fixture for every app. The suite ran three sweeps with a rotated app order. The
original report selected the best sweep median, which biases estimates upward;
this table instead uses the **median of the three per-sweep medians**. Ranges
are the lowest–highest sweep medians, not confidence intervals. The source
snapshot was dirty and is not reproducible from the current checkout. Full
reanalysis and caveats: [`bench/results/2026-12-15-reanalysis.md`](../../bench/results/2026-12-15-reanalysis.md)
(raw wrk output and original summary remain under `bench/results/2026-12-15-real/`).

Median req/s (one machine, i7-4720HQ, PHP 8.4.28 — not portable):

| Scenario | Stride | Plain PHP | Slim 4 | Symfony 8.2 | Laravel 12 |
|---|---:|---:|---:|---:|---:|
| S0 health | 8,220 | 11,132 | 5,249 | 2,507 | 1,630 |
| S1 JSON route | 8,100 | 11,066 | 5,101 | 2,381 | 1,598 |
| S2 validation (valid POST) | 7,918 | 10,706 | 5,004 | 2,366 | 1,563 |
| S2i validation (invalid POST) | 7,737 | 10,635 | 5,058 | 2,358 | 1,505 |
| S3 response/middleware semantics* | 8,354 | 10,925 | 5,266 | 2,603 | 1,531 |
| S4 DB single query | 6,680 | 7,289 | 4,199 | 2,225 | 1,406 |
| S5 DB multiple queries (n=10) | 4,852 | 7,009 | 3,732 | 2,139 | 1,334 |
| S6 DB write/transaction | 179 | 187 | 153 | 147 | 157 |

On this machine Stride's S0 median is ~1.57x Slim 4, ~3.28x Symfony 8.2 and
~5.04x Laravel 12, at ~74% of plain PHP. Stride is ~92% of plain PHP on S4 and
~69% on S5. Those ratios describe only these minimal fixtures. S3 does not have
equal middleware work: the plain fixture adds four headers inline, Symfony uses
three response listeners and adds its fourth header in the controller, while
the other framework fixtures run middleware stacks. Read it as a response
semantics check, not a clean middleware-overhead ranking.

S5 is the largest relative drop vs plain PHP. The earlier explanation that
Stride prepares on every call was incorrect: `PdoDatabase` caches prepared
statements by SQL (bounded at 64 statements) and closes cursors after execution.
Stride's fixture still pays repeated `Database` calls, parameter binding and
cursor/fetch handling; the other fixtures retain a statement and use direct
`execute(array)` calls in the loop. This is a useful profiling target, but the
fixture difference does not isolate a single abstraction cost. S6 sits around
147–187 req/s, where SQLite's single-writer commits dominate. Stride worker mode
is separate from these FPM numbers: recorded single-connection keep-alive runs
are client-bound observations, not worker-scaling or server-capacity
measurements (`bench/results/worker-2026-12-14.md`).

*S3 has non-equivalent fixture implementations as described above.*

The original best-of-three report is superseded by this reanalysis. The
2026-12-14 report had no Laravel row and is older exploratory data; neither
capture should be treated as a reproducible release gate.

**Read this first (for the modeled tables below):** no framework was installed and no
HTTP benchmark was run when this page was written. The tables below are
order-of-magnitude models built from Stride's design microbenchmarks, common PHP-FPM
behavior, and the assumptions in §1. They are for design direction only. **Do not quote
them as measured results.**

---

## 1. What is being compared

The model assumes the same trivial API on every framework:

| Scenario | Request | Work |
|---|---|---|
| Health | `GET /health` | return `{"ok":true}` |
| Dynamic route | `GET /users/{id}` | match one integer param, return small JSON |
| Write | `POST /users` | parse ~300 B JSON, validate 3 fields, return 201 |

Assumptions:

- PHP 8.4, opcache on, JIT off, nginx + PHP-FPM.
- **One FPM worker, one modern x86 vCPU.** Throughput is per worker, not cluster capacity.
- No database, cache, network, filesystem or logging. This isolates framework CPU.
- Memory is warm RSS per worker after the first request, not peak and not opcache shared
  memory.
- Worker-mode frameworks (Hyperf, RoadRunner) are measured after warm-up, because their
  whole point is to remove per-request boot.

**These are not apples-to-apples for full applications.** Laravel and Symfony include ORM,
auth, queue integrations and much more. Stride is an API core with optional ORM and queue
packages and built-in event/CQRS primitives. A fair end-to-end test must use the same
features on every side; §6 explains why that usually shrinks the gap.

---

## 2. Stride design inputs

Measured on this machine on 2026-12-12: Intel i7-4720HQ, Linux 7.1.5, PHP 8.4.28 CLI,
`opcache.enable_cli=0`. These are microbenchmarks, not framework numbers.

| Operation | Measured cost |
|---|---|
| Static route map lookup (100 or 1,000 keys) | ~40–42 ns |
| Combined regex, 20 dynamic routes | ~1.08 µs |
| Per-route regex loop, 20 routes | ~2.30 µs |
| Radix tree, 20–1,000 dynamic routes | ~0.35–0.38 µs |
| Construct 3-object dependency graph | ~0.38–0.39 µs |
| `json_encode`, small object | ~0.27 µs |
| `json_decode`, small object | ~0.72 µs |
| 1,000-arm `match` dispatch | ~63 ns |

The combined regex also has a hard ceiling: it fails with PCRE `Internal error` above roughly
1,600 routes because the 8-bit pattern-size limit is about 64 KiB. The radix tree is therefore
the production router, not a micro-optimization.

The important conclusion: **route matching, dispatch and object construction are small; boot,
autoloading, I/O and framework setup dominate.** That is why Stride removes the runtime
container and compiles the graph instead of micro-optimizing PHP syntax.

---

## 3. Modeled CPU cost and throughput

“Framework CPU above bare PHP” is the part Stride can actually remove. “Total CPU” adds the
PHP-FPM/SAPI baseline. “req/s” is a single-worker, CPU-bound estimate.

| Runtime | Modeled CPU above bare PHP | Modeled total CPU per request | Modeled req/s, 1 worker | Relative to bare PHP |
|---|---:|---:|---:|---:|
| Bare PHP | 0 | 80–200 µs | 5k–12k | 1.0× |
| **Stride (PHP engine)** | 50–200 µs | 150–400 µs | **2.5k–6.5k** | 0.4–0.7× |
| **Stride (native engine)** | 40–180 µs | 130–380 µs | **2.6k–7.5k** | 0.4–0.8× |
| Slim 4 | 0.5–1.5 ms | 0.6–1.7 ms | 0.6k–1.7k | 0.08–0.2× |
| Laravel 11 (cached) | 4–12 ms | 4–12 ms | 80–250 | 0.01–0.03× |
| Symfony 7 (compiled) | 1.5–5 ms | 1.5–5 ms | 200–650 | 0.02–0.08× |
| CodeIgniter 4 | 1–3 ms | 1–3 ms | 330–1000 | 0.05–0.12× |
| CakePHP 5 | 2–5 ms | 2–5 ms | 200–500 | 0.03–0.06× |
| Yii 2 | 2–5 ms | 2–5 ms | 200–500 | 0.03–0.06× |
| Laminas / Mezzio | 2–6 ms | 2–6 ms | 170–500 | 0.02–0.06× |
| Phalcon 5 | 0.4–1.2 ms | 0.5–1.4 ms | 700–2000 | 0.1–0.3× |
| Hyperf 3 (Swoole worker) | 30–100 µs | 30–100 µs | 10k–30k | 2–4× (worker) |
| Slim 4 + RoadRunner | 100–300 µs | 100–300 µs | 3k–10k | 0.6–1.2× (worker) |

How to read it:

- **Stride is designed to sit near Slim and Phalcon**, not near Laravel/Symfony, because it
  boots almost nothing and has no runtime container.
- **Stride does not beat bare PHP.** It removes framework overhead; it cannot remove the
  interpreter or FPM.
- **Hyperf and RoadRunner can beat Stride on raw throughput** because they keep the process
  alive. Stride's answer to that is M3 worker mode (implemented; measured in
  `bench/results/worker-2026-12-14.md`), which is experimental in 1.x.
- The **native engine is a small constant-factor change**, not a 10× jump. At low route
  counts, extension call overhead may erase the gain.

### 3.1 Hot-path costs

| Runtime | Boot per request (warm) | Route match, 20 dynamic routes | Validation, 3 fields | Note |
|---|---:|---:|---:|---|
| Bare PHP | 20–100 µs | — | — | no framework |
| Stride (PHP) | 0.1–0.4 ms | ~0.35–0.38 µs | 1–5 µs | artifact include + construct; radix router |
| Stride (native) | 0.1–0.4 ms | ~0.35–2.5 µs | 1–5 µs | ext call overhead; wins at scale, not guaranteed at 20 routes |
| Slim 4 | 1–4 ms | 1–5 µs | 20–100 µs | FastRoute + external validator |
| Laravel 11 | 4–15 ms | 10–50 µs | 20–100 µs | with config/route cache |
| Symfony 7 | 1.5–6 ms | 5–20 µs | 20–80 µs | compiled container |
| CodeIgniter 4 | 1–3 ms | 5–20 µs | 20–80 µs | |
| CakePHP 5 | 2–5 ms | 10–40 µs | 20–80 µs | |
| Yii 2 | 2–5 ms | 10–40 µs | 20–80 µs | |
| Laminas / Mezzio | 2–6 ms | 5–20 µs | 20–80 µs | |
| Phalcon 5 | 0.4–1.5 ms | 1–3 µs | 5–20 µs | C extension |
| Hyperf 3 | 100–500 ms once | 1–3 µs | 5–20 µs | worker; ~0 boot per request after warm-up |
| Slim 4 + RoadRunner | 50–300 ms once | 1–5 µs | 20–100 µs | worker; ~0 boot per request after warm-up |

The native router is expected to shine with **hundreds or thousands of routes**, not with a
handful. The PHP radix router is already flat across route counts, so native routing is a
constant-factor play; the PHP engine no longer needs the extension for route scale. This is
exactly why native primitives are **benchmark-gated**.

---

## 4. Modeled memory usage

Warm RSS per worker. Actual application classes, extensions, opcache and autoloaded code
dominate real numbers.

| Runtime | Modeled RSS per worker | Why |
|---|---:|---|
| Bare PHP | 2–4 MB | interpreter + minimal extensions |
| **Stride (PHP)** | **4–8 MB** | tiny runtime, no third-party packages |
| **Stride (native)** | **5–10 MB** | PHP engine + Rust extension |
| Slim 4 | 6–12 MB | PSR-7/15 stack + app |
| Laravel 11 | 18–40 MB | container, facades, providers, framework classes |
| Symfony 7 | 14–28 MB | compiled container + components |
| CodeIgniter 4 | 8–16 MB | smaller full-stack framework |
| CakePHP 5 | 12–22 MB | full-stack MVC |
| Yii 2 | 10–20 MB | full-stack MVC |
| Laminas / Mezzio | 12–24 MB | components + middleware stack |
| Phalcon 5 | 8–16 MB | C extension keeps PHP-side footprint lower |
| Hyperf 3 | 30–80 MB | Swoole + coroutine runtime + app |
| Slim 4 + RoadRunner | 15–30 MB PHP worker + 10–20 MB Go server | two processes, one app |

Caveats:

- FPM memory scales with **workers × RSS**. A 30 MB framework at 32 workers needs roughly
  1 GB before application data.
- Worker-mode frameworks keep state alive; memory can grow if the app leaks. FPM discards
  state every request.
- Opcache shared memory is usually reported separately and is not per-worker RSS.

---

## 5. Other comparison terms

Numeric scores are design-stage opinions, **not measurements**. 0 = absent/unproven,
5 = excellent.

| Framework | DX | Ecosystem | Runtime simplicity | Type safety | Built-ins | Ops simplicity | Maturity |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Stride (PHP, design)** | 3 | 0 | 5 | 5 | 2 | 5 | 0 |
| **Stride (native, design)** | 3 | 0 | 4 | 5 | 2 | 4 | 0 |
| Laravel 11 | 5 | 5 | 2 | 2 | 5 | 3 | 5 |
| Symfony 7 | 3 | 5 | 2 | 4 | 5 | 3 | 5 |
| Slim 4 | 4 | 3 | 5 | 3 | 1 | 5 | 5 |
| CodeIgniter 4 | 5 | 3 | 4 | 2 | 4 | 5 | 5 |
| CakePHP 5 | 4 | 3 | 3 | 3 | 4 | 4 | 5 |
| Yii 2 | 3 | 3 | 3 | 2 | 4 | 4 | 5 |
| Laminas / Mezzio | 2 | 3 | 4 | 3 | 2 | 4 | 5 |
| Phalcon 5 | 2 | 2 | 4 | 2 | 4 | 2 | 4 |
| Hyperf 3 | 3 | 2 | 2 | 3 | 4 | 1 | 3 |
| Slim 4 + RoadRunner | 3 | 3 | 3 | 3 | 1 | 2 | 4 |

What the columns mean:

- **DX:** how quickly a typical developer can build and change an API. Laravel and
  CodeIgniter lead; Stride is unproven but deliberately NestJS-shaped.
- **Ecosystem:** packages, integrations, hiring, answers. Stride starts at zero.
- **Runtime simplicity:** how much machinery runs per request. Stride and Slim are minimal;
  Laravel and Symfony carry a container and many services.
- **Type safety:** how much the framework helps catch wiring and DTO mistakes before runtime.
  Stride's compiler is the differentiator here.
- **Built-ins:** ORM, auth, queue integrations, mail, events, validation. Stride keeps the
  core lean; typed queues and the ORM are optional packages, while events/CQRS are built in.
- **Ops simplicity:** how easy it is to deploy and operate. FPM + plain PHP is the easiest;
  Swoole/RoadRunner add process management, extensions and state-leak risks.
- **Maturity:** production history, edge cases, docs. Stride has none yet; this is the
  biggest honest disadvantage.

### 5.1 Architecture and execution model

| Framework | Wiring | Routing | Validation | Concurrency |
|---|---|---|---|---|
| Stride | AOT-compiled graph, no runtime container | static map + generated radix tree, optional native radix | compiled straight-line validators | synchronous process-per-request (FPM) by default; optional Swoole/Fiber runtimes and experimental Rust HTTP workers |
| Laravel | runtime container + facades | route collection, regex per route | runtime validator + rule objects | process-per-request |
| Symfony | compiled container + runtime services | route matcher, compiled matchers | runtime validator + constraints | process-per-request |
| Slim | PSR-11 container + PSR-15 middleware | FastRoute | external package | process-per-request |
| CodeIgniter | lightweight runtime services | route collection | runtime validation | process-per-request |
| CakePHP | runtime container | route collection | runtime validation | process-per-request |
| Yii | runtime DI container | URL manager + rules | runtime validation | process-per-request |
| Laminas / Mezzio | PSR-11 container + middleware | FastRoute | external package | process-per-request |
| Phalcon | C extension + PHP services | C router | C/PHP validation | process-per-request |
| Hyperf | runtime container + coroutines | C/PHP router | runtime validation | coroutine worker |
| Slim + RoadRunner | PSR-11 + PSR-15 | FastRoute | external package | PHP worker loop |

Stride's bet is that **wiring is static**, so the first four columns can be resolved at build
time. Laravel and Symfony already cache parts of this, but they still keep a container and
runtime service lookups in the request path.

---

## 6. What the numbers mean in a real app

Framework CPU is only one part of request time. If a request spends most of its time waiting
for PostgreSQL, Redis or an upstream API, a faster framework does little.

Using Amdahl's law:

```text
T = T_other + T_framework
speedup = T_old / (T_other + T_framework / k)
```

Two examples:

| Framework share of request | Framework 5× faster | Overall speedup |
|---:|---:|---:|
| 10% | 5× | ~1.09× |
| 30% | 5× | ~1.32× |
| 50% | 5× | ~1.67× |
| 80% | 5× | ~2.78× |

For a typical CRUD API, the framework share is often 10–30%. Stride's advantage is largest
for **CPU-bound APIs, high route counts, JSON-heavy responses and latency-sensitive
services** — and smallest for **database-bound CRUD**.

---

## 7. PHP engine vs native engine

These are two implementations of the same Stride runtime primitives. They are **not**
different PHP versions, and “native” does not mean the controllers are compiled to machine
code.

### 7.1 PHP engine

The router, JSON handling and other hot primitives are written in plain PHP. The application
runs on any PHP 8.3+ with no extension.

- Ships by default.
- Zero build/deployment coupling.
- Easy to debug, profile and modify.
- Router: generated static map + radix tree (no combined PCRE; no route-count ceiling).
- JSON: PHP's `ext/json`.
- Performance: very fast for an API framework; no extension call overhead.

### 7.2 Native engine

The same primitives are implemented in Rust and exposed to PHP as an extension through
`ext-php-rs`. The PHP application, controllers and generated artifact are unchanged. Only
the hot primitive is replaced.

- Optional; loaded as a `.so`.
- Router: Rust radix tree (`matchit`) with typed validation.
- JSON: optional Rust codec, shipped only if it beats `ext/json` after zval marshalling.
- Must match the PHP ABI (8.3/8.4/8.5, Linux/macOS).
- If missing or incompatible, Stride falls back to the PHP engine.
- Performance: potentially faster at scale, but every call crosses the PHP ↔ Rust boundary.

**Native engine is not the same as worker mode.** The engine choice is *what runs the
router/JSON*. Worker mode is *how the process serves requests*. You can run:

| Combination | Per-request boot | Router/JSON |
|---|---|---|
| PHP engine + FPM | yes | PHP |
| Native engine + FPM | yes | Rust |
| PHP engine + worker | no | PHP |
| Native engine + worker | no | Rust |

Worker mode is the bigger lever for throughput; the native engine is the smaller,
benchmark-gated lever.

### 7.3 Which one is better?

**Default answer: the PHP engine.** It is portable, debuggable, has no ABI risk, and is
already designed to be fast. Most applications will not notice a difference.

Choose the native engine only when **all** of these are true:

1. A real profile shows routing or JSON is a meaningful part of request time.
2. The benchmark shows a win after marshalling overhead, not just inside Rust.
3. You can build and ship a PHP-version-specific extension.
4. You have a tested fallback and a rollback path.

The native engine is most likely to win with:

- very large route tables (hundreds to thousands of routes);
- JSON-heavy responses where a Rust codec actually beats `ext/json`;
- high-throughput services where a microsecond per request matters.

It is least likely to win with:

- small route tables, where extension call overhead can dominate;
- database-bound CRUD;
- shared hosting or teams that cannot manage PHP extensions.

**Short version:** PHP engine for correctness, portability and most workloads; native engine
for measured, high-scale hot paths; worker mode for the large throughput jump. None of them
fixes a slow database.

---

## 8. When each framework is a good fit

| Need | Best fit |
|---|---|
| Fast FPM API with NestJS-like structure | **Stride (PHP engine)** — projected |
| Same, with large route tables or JSON-heavy hot paths | **Stride (native engine)** — projected, benchmark first |
| Maximum raw throughput and can operate workers | Hyperf, Slim + RoadRunner |
| Largest ecosystem and fastest product delivery | Laravel |
| Long-lived enterprise app, reusable components | Symfony |
| Minimal PSR-7/PSR-15 API | Slim, Mezzio |
| Simple CRUD, shared hosting, low learning curve | CodeIgniter |
| Conventional full-stack MVC | CakePHP, Yii |
| C-extension speed with a smaller ecosystem | Phalcon |
| Compile-time DI and app-graph checks | **Stride** — projected |

Stride is not trying to replace Laravel or Symfony. It is trying to be the **small, fast,
compiled core for API services** where those frameworks' runtime machinery is unnecessary.

---

## 9. How to replace these estimates with real numbers

The M1 benchmark plan:

- **Apps:** bare PHP, Stride (PHP engine), Stride (native engine later), Slim 4, Laravel 11,
  Symfony 7. Same routes, same JSON, same validation.
- **Scenarios:** `GET /health`, `GET /users/{id}`, `GET /users?page=2`, `POST /users`.
- **Routing scale:** 10, 100, 1,000 and 5,000 routes; the 5,000-route case proves the PHP
  radix engine has no combined-PCRE ceiling (the old design fails above ~1,600).
- **Methods:** in-process kernel CPU benchmark first; then nginx + PHP-FPM for FPM apps;
  `oha` or `wrk` for worker mode.
- **Protocol:** 30 s per run, concurrency 50, three runs, median; CPU pinning with
  `taskset`; same PHP/opcache settings.
- **Record:** hardware, OS, PHP version, opcache/JIT settings, framework versions, commit
  hash and date.
- **Publish:** raw results under `bench/results/`, no cherry-picking.
- **Gate:** a native primitive ships only if it beats the PHP engine in the real harness.

The framework-to-framework estimates in this file remain **modeled assumptions**.
The separate Stride async and parallel experiments below are measured, but are
not cross-framework comparisons or portable capacity claims.

---

## 10. Summary

- **Stride (PHP)** is modeled as a top-tier FPM API framework: near Slim/Phalcon on CPU,
  far below Laravel/Symfony on boot cost, while offering compile-time DI and validation.
- **Stride (native)** is a modest constant-factor improvement, not a rewrite. It may lose on
  small route tables and win on large ones.
- **Hyperf and RoadRunner** win raw throughput by removing per-request boot; they pay in
  operational complexity. Stride offers an experimental Rust HTTP worker and a separate
  optional Swoole coroutine and Amp/Revolt Fiber runtimes, with distinct
  performance and deployment tradeoffs. Fiber has MySQL/PostgreSQL/Redis
  protocol adapters and a measured one-worker comparison; it remains limited to
  one server worker and its SQL DSN support is intentionally narrower than PDO.
- **Laravel and Symfony** remain the better choice for ecosystem, built-ins and mature
  product delivery.
- In real applications, **database and network time dominate**; framework speed matters most
  when the workload is CPU-bound or latency-sensitive.
- **PHP engine is the default and usually the better choice. Native engine is an opt-in
  optimization for measured hot paths.**

## Appendix: measured async I/O and parallel-task experiments (2027-01-01)

These are separate Stride experiments, **not comparisons against the frameworks
in this document**. The original I/O harness used PHP 8.4.28 NTS, Swoole 6.3.3,
four workers, 64-connection pools, client concurrency 64, and a 50 ms wait. The
reported memory is peak PSS across each server process tree. Results below are
the medians recorded in the raw reports:

| Scenario | PHP-FPM req/s / p95 / PSS | Swoole req/s / p95 / PSS |
|---|---:|---:|
| Simulated wait | 78.2 / 823.56 ms / 32.9 MiB | 1,221.4 / 58.39 ms / 42.5 MiB |
| MySQL `SLEEP` | 77.5 / 832.10 ms / 32.6 MiB | 1,207.1 / 60.83 ms / 53.6 MiB |
| PostgreSQL `pg_sleep` | 72.7 / 889.92 ms / 34.8 MiB | 1,191.2 / 65.10 ms / 44.4 MiB |
| Redis blocking wait | 74.7 / 861.29 ms / 32.5 MiB | 1,143.5 / 63.16 ms / 42.9 MiB |

This synthetic wait-heavy workload demonstrates overlap, not a general
15×-capacity promise: at concurrency 1, all engines remain near the imposed
50 ms service time. Swoole also uses more worker-tree PSS at the measured
concurrency. See
[`2027-01-01-async-bench.md`](../../bench/results/2027-01-01-async-bench.md)
and [`2027-01-01-async-pgsql-bench.md`](../../bench/results/2027-01-01-async-pgsql-bench.md)
for methodology and all percentiles.

### Fiber comparison (single worker)

A separate sweep used PHP 8.4.28 NTS with one FPM child, one Swoole worker, and
one Fiber server; SQL pool maximum was eight, client concurrency was 1/16/64,
and each server-side wait was nominally 50 ms. At concurrency 64:

| Scenario | FPM req/s (p50 / p95 ms, PSS MiB) | Swoole req/s (p50 / p95 ms, PSS MiB) | Fiber req/s (p50 / p95 ms, PSS MiB) |
|---|---:|---:|---:|
| Simulated wait | 19.6 (2,658 / 3,270; 29.3) | 1,204.5 (51 / 60; 25.0) | 1,197.2 (52 / 60; 26.7) |
| MySQL `SLEEP` | 19.2 (2,663 / 3,340; 29.3) | 158.5 (403 / 412; 25.3) | 150.1 (417 / 432; 26.9) |
| Redis blocking wait | 10.0 (4,199 / 6,436; 29.2) | 635.2 (101 / 111; 25.5) | 607.3 (102 / 141; 31.5) |

This is a controlled wait-overlap experiment, not a CPU-bound throughput or
production capacity claim. At concurrency 1, all runtimes remain near the
imposed wait; at higher concurrency, FPM is constrained by its single child.
The eight-connection SQL pool bounds in-flight database work, explaining the
longer per-request latency at concurrency 64. Redis `BLPOP` reports roughly
100 ms for the nominal 50 ms timeout in this fixture. Fiber matched Swoole
closely for simulated waits, with somewhat lower SQL/Redis throughput and
higher Redis tail latency/PSS in this run. The listener enables TCP_NODELAY;
without it the Fiber smoke benchmark showed an avoidable ~43 ms small-response
delay. Results and full percentile tables:
[`2027-01-01-fiber-async-bench.md`](../../bench/results/2027-01-01-fiber-async-bench.md).

The CPU benchmark used 16 PHP tasks with 25,000 SHA-256 rounds each. On NTS,
`ProcessThreadPool` measured 152.0 ms / 96.6 ms / 90.8 ms at 2 / 4 / 8
workers, versus 279.3 ms inline; `SwooleTaskPool` measured 199.8 / 144.2 /
93.1 ms. On ZTS, `ParallelThreadPool` measured 157.4 / 159.8 / 120.8 ms at
2 / 4 / 8 workers, versus 281.1 ms inline. A separate Rust `NativePool`
hash-batch workload measured 8.3 ms at eight workers versus 17.0 ms for PHP
`hash()`; the input and implementation differ, so that row is not directly
comparable to the PHP task rows. See the dated NTS and ZTS thread reports for
full details.
