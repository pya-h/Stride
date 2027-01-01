# Stride real-HTTP benchmark — 2027-01-01

**Status:** measured on one machine with the harness in `bench/real.php`. Raw wrk output is in `bench/results/2027-01-02-s2i-retry/raw/`; the machine-readable summary is `summary.json` next to this report. This file is generated from that JSON — numbers are not hand-copied.

## Methodology

- Workload tool: `wrk` (wrk debian/4.1.0-4+b1 [epoll] Copyright (C) 2012 Will Glozer), 4 threads, 50 connections.
- Per app: endpoint verification over HTTP first (status + decoded JSON + S3 middleware headers), then a 2s warmup on S0, then 3 measured runs of 2s per scenario. Within each sweep, throughput and latency are medians across runs.
- The whole suite was repeated in 3 sweeps with a rotated app order. Reported throughput and latency are the median of the per-sweep medians; ranges and CV are computed across sweep medians. These ranges describe observed spread and are not confidence intervals.
- Runtime: nginx + php-fpm (8 static workers, opcache on, JIT off, validate_timestamps=0, no preload). Server: nginx version: nginx/1.30.6; PHP 8.4.28 (fpm-fcgi) (built: Nov 20 2026 13:53:59) (NTS).
- Database: SQLite file (`var/bench.sqlite`, 1,000 seeded rows from `bench/seed-db.php`), reseeded before the DB scenarios and before every S6 run. This isolates framework + PDO/SQLite cost; it is not a network-database result. S6 writes serialize on SQLite's single writer under default journal/synchronous settings, so S6 throughput mostly measures the database, not the framework.
- S7 (streaming/SSE) is omitted from this report: SSE semantics differ per framework and are covered by Stride's streaming example/tests instead.
- PHP opcache (CLI probe): `opcache.enable_cli=0`, `opcache.jit=off`. Under FPM the pool enables opcache with JIT off (see above).

## Environment

| Key | Value |
|---|---|
| Date | 2027-01-01T20:51:25+00:00 |
| Stride commit | `4f1cefe8b255cc393262300b9fdbbf6303583677+dirty` |
| Source status | `172 changed path(s); see summary.json` |
| OS / kernel | Linux paya 7.1.5+kali-amd64 #1 SMP PREEMPT_DYNAMIC Kali 7.1.5-1kali1 (2026-07-29) x86_64 |
| CPU | Intel(R) Core(TM) i7-4720HQ CPU @ 2.60GHz (8 logical cores) |
| Governor | schedutil (turbo disabled: no; not changed for this run) |
| PHP | 8.4.28 (cli) |
| Extensions | opcache 8.4.28, PDO 8.4.28, pdo_sqlite 8.4.28 |
| stride | stride/framework repo (4f1cefe), stride/db repo packages/db |
| slim | nikic/fast-route 1.4.0, slim/psr7 1.8.2, slim/slim 4.16.1 |

## Results (median of per-sweep medians, req/s)

Latency percentiles are wrk's (it emits p50/p75/p90/p99, no p95). `errors` counts socket errors plus non-2xx responses, except S2i where 422 is the expected response. RSS sums per-process VmRSS over the server tree (nginx + php-fpm master/workers, or the `php -S` process) after the scenario runs; shared opcache pages are counted in every worker, so read RSS as relative, not absolute footprint.

### S2i validation (invalid POST → 422)

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,299 | 6,250–6,585 | 2.3 | 7.49 | 8.44 | 9.86 | 0 | 247.1 |
| slim | 3,666 | 3,578–3,952 | 4.3 | 12.40 | 16.25 | 22.24 | 0 | 247.0 |

## Cross-sweep spread

Each cell is the range of per-sweep medians (lowest–highest) for the same app/scenario. It is descriptive spread from the sweep blocks, not a confidence interval or proof that background load only moved results downward.

| App | S2i |
|---|---:|
| stride | 6,250–6,585 |
| slim | 3,578–3,952 |

## Caveats

- One laptop-class machine (see Environment); numbers are not portable and include nginx/FPM and loopback costs.
- The machine was shared with desktop workloads during some sweeps; interference can raise or lower an observed sample. Use the sweep ranges to judge stability, and do not treat sweep blocks as a confidence interval.
- Governor/turbo were recorded, not pinned; expect run-to-run variance (CV columns) and thermal effects on long runs.
- Fixtures are minimal by design: no auth, no ORM, no additional middleware beyond the S3 scenario, no TLS. S3 does not have equivalent middleware implementations across fixtures. Real apps spend more time in business logic and I/O.
- Symfony and Laravel DB access uses raw PDO (no Doctrine/Eloquent) to isolate framework overhead. Laravel runs with `php artisan optimize` (config/route/event/view caches), matching a production deployment.
- Stride worker mode is reported separately from FPM (see `bench/results/worker-*.md`); numbers here are per-request FPM/`php -S` only.

## How to rerun

```bash
php bench/real.php --apps=stride,slim --scenarios=S2i --runs=3 --duration=2s --warmup=2s --connections=50 --threads=4 --runtime=fpm --fpm-workers=8 --sweeps=3
```

Requirements: `wrk`, plus `nginx` and `php-fpm8.4` for `--runtime=fpm` (or use `--runtime=builtin` for a labelled dev sanity check). Fixture dependencies install automatically when `vendor/` is missing (disable with `--skip-install`).
