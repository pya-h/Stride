# Benchmarks

## Microbenchmarks (in-process)

```bash
php bench/run.php      # kernel/router micro-costs -> bench/results/kernel-*.md
php bench/engines.php  # PHP vs native router (extension required)
php bench/worker.php   # Stride worker loopback throughput (extension required)
```

## Async I/O and task-pool benchmarks

`bench/async.php` compares supported server runtimes on controlled wait-heavy
requests and, when configured, real MySQL/PostgreSQL/Redis waits. It reports
throughput, latency percentiles, errors, and process-tree PSS; use it alongside,
not instead of, the CPU/task-pool benchmark.

```bash
# Dedicated simulated 50 ms wait; no database credentials needed
php bench/async.php --engines=fpm,native,swoole --scenarios=sim \
  --concurrency=1,16,64 --duration=3s --warmup=1s --runs=3 --workers=4

# CPU/task execution backends available in this PHP build
php bench/threads.php
```

FPM comparisons require nginx, PHP-FPM, and `wrk`; native requires the Stride
extension; Swoole requires `ext-swoole` or `ext-openswoole`. MySQL,
PostgreSQL, Redis, and Fiber scenarios have their own optional runtime and
environment requirements documented by `bench/async.php` and the
[`stride/async-fiber`](../packages/async-fiber/README.md) package. A skipped
backend means it was unavailable or not configured for that run, not that its
performance is zero. Use a dedicated machine, repeat whole sweeps, and retain
the JSON/raw output with the rendered report.

The 2027-01-01 simulated-wait run is in
[`results/2027-01-02-async-final-bench.md`](results/2027-01-02-async-final-bench.md);
it is not a database benchmark. Existing database/Fiber measurements and their
methodology are linked from the report and root README.

## Real-HTTP benchmark (M5)

`bench/real.php` serves each fixture app over real HTTP (nginx + php-fpm by
default), verifies every endpoint, then measures with `wrk`
(warmup + 5 runs per scenario, medians reported).

```bash
# Full run (all apps/scenarios, defaults)
php bench/real.php

# Subset / quicker smoke runs
php bench/real.php --apps=stride,plain --scenarios=S0,S1,S2 --runs=3 --duration=2s
php bench/real.php --apps=stride --runtime=builtin --only-verify   # dev sanity check

# Knobs: --connections=50 --threads=4 --fpm-workers=8 --warmup=2s
#        --sweeps=3        # repeat the whole suite, rotated app order,
#                          # report median of sweep medians and their range
#        --out=bench/results/<date>-real --skip-install
```

A single sweep on a busy desktop machine is noisy. `--sweeps=N` repeats the
whole suite N times, rotating the app order each sweep. Reports use the median
of per-sweep medians, with the observed low–high sweep range and coefficient of
variation. This reduces sensitivity to one unusually high or low sweep; the
range is descriptive, not a confidence interval. Interference may move samples
in either direction.

```bash
# Recommended for publishable numbers on a shared machine
php bench/real.php --sweeps=3
```

Requirements: `wrk`, and for `--runtime=fpm` also `nginx` + `php-fpm8.4`
(Debian/Ubuntu packages `wrk nginx php8.4-fpm`). `--runtime=builtin` uses
`php -S` and is labelled a development sanity check, not production numbers.

### Fixture apps (`bench/apps/`)

Fixtures implement the same endpoint outcomes for S0–S6 (see `bench/real.php`
header), though S3's middleware implementation differs by framework. DB
scenarios use the same seeded SQLite file (`bench/seed-db.php`,
1,000 deterministic rows):

| App | What it is |
|---|---|
| `stride/` | Stride bench app: compiled via `stride build`, `stride/db` PDO routes |
| `plain/` | No framework: manual routing/validation/PDO in one file |
| `slim/` | Slim 4 minimal app (`composer install` on first run) |
| `symfony/` | Symfony 8.2 skeleton, attribute-routed controller, raw PDO |
| `laravel/` | Laravel 12 minimal app, production caches via `php artisan optimize`, raw PDO |

Outputs per run: `bench/results/<date>-real/summary.json`,
`bench/results/<date>-real/raw/*.txt` (raw wrk output) and
`bench/results/<date>-real-bench.md` (rendered from the JSON).

### Caveats

Single machine; governor/turbo recorded in the report, not pinned.
SQLite is a local file (framework + PDO cost), not a network database.
The native worker is measured separately (`bench/results/worker-*.md`); it
multiplexes sockets, but its PHP callbacks remain serial per worker. This is
not equivalent to Swoole/Fiber coroutine overlap.

### Incremental build timing

The microbenchmarks above measure request/runtime cost and are not a build
compiler benchmark. Repeated local skeleton builds on the implementation
machine (PHP 8.4.28, 2026-12-29) measured an ordinary rebuild at roughly
45–60 ms wall time and an unchanged `--incremental` build at roughly 34–38 ms.
This is directional evidence for build-command overhead only, not a portable
compiler or large-project result. The persistent discovery cache affects
metadata scanning on builds that do not skip; there is no automated build
benchmark in `bench/run.php` yet.
