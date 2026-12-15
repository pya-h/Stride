# Stride real-HTTP benchmark — 2026-12-14

> **Superseded by [`2026-12-15-real-bench.md`](../2026-12-15-real-bench.md).** This run had no Laravel row and was measured with a single sweep on a busier machine (Stride S0 6,828 vs 8,669 in the newer report). Kept for history; do not quote as current.

**Status:** measured on one machine with the harness in `bench/real.php`. Raw wrk output is in `bench/results/2026-12-14-real/raw/`; the machine-readable summary is `summary.json` next to this report. This file is generated from that JSON — numbers are not hand-copied.

## Methodology

- Workload tool: `wrk` (wrk debian/4.1.0-4+b1 [epoll] Copyright (C) 2012 Will Glozer), 4 threads, 50 connections.
- Per app: endpoint verification over HTTP first (status + decoded JSON + S3 middleware headers), then a 2s warmup on S0, then 5 measured runs of 2s per scenario. Tables show the **median** across runs, with min–max and coefficient of variation (CV) for throughput.
- Runtime: nginx + php-fpm (8 static workers, opcache on, JIT off, validate_timestamps=0, no preload). Server: nginx version: nginx/1.30.6; PHP 8.4.28 (fpm-fcgi) (built: Nov 20 2026 13:53:59) (NTS).
- Database: SQLite file (`var/bench.sqlite`, 1,000 seeded rows from `bench/seed-db.php`), reseeded before the DB scenarios and before every S6 run. This isolates framework + PDO/SQLite cost; it is not a network-database result. S6 writes serialize on SQLite's single writer under default journal/synchronous settings, so S6 throughput mostly measures the database, not the framework.
- S7 (streaming/SSE) is omitted from this report: SSE semantics differ per framework and are covered by Stride's streaming example/tests instead.
- PHP opcache (CLI probe): `opcache.enable_cli=0`, `opcache.jit=off`. Under FPM the pool enables opcache with JIT off (see above).

## Environment

| Key | Value |
|---|---|
| Date | 2026-12-14T23:52:40+00:00 |
| Stride commit | `2ce8e63721c8510038a36c52e66a4c6907342dd8` |
| OS / kernel | Linux paya 7.1.5+kali-amd64 #1 SMP PREEMPT_DYNAMIC Kali 7.1.5-1kali1 (2026-07-29) x86_64 |
| CPU | Intel(R) Core(TM) i7-4720HQ CPU @ 2.60GHz (8 logical cores) |
| Governor | schedutil (turbo disabled: no; not changed for this run) |
| PHP | 8.4.28 (cli) |
| Extensions | opcache 8.4.28, PDO 8.4.28, pdo_sqlite 8.4.28 |
| stride | stride/framework repo (d80bb05; pre-rewrite hash, same content as `2ce8e63`), stride/db repo packages/db |
| plain | none plain PHP (no framework) |
| slim | nikic/fast-route 1.4.0, slim/psr7 1.8.2, slim/slim 4.16.1 |
| symfony | symfony/framework-bundle v8.2.1, symfony/http-kernel v8.2.1, symfony/routing v8.2.1 |

## Results (median req/s across runs)

Latency percentiles are wrk's (it emits p50/p75/p90/p99, no p95). `errors` counts socket errors plus non-2xx responses, except S2i where 422 is the expected response. RSS sums per-process VmRSS over the server tree (nginx + php-fpm master/workers, or the `php -S` process) after the scenario runs; shared opcache pages are counted in every worker, so read RSS as relative, not absolute footprint.

### S0 health

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,828 | 6,725–7,319 | 3.2 | 6.86 | 7.78 | 9.37 | 0 | 200.5 |
| plain | 7,847 | 6,972–8,635 | 7.1 | 5.98 | 7.09 | 8.55 | 0 | 182.6 |
| slim | 3,547 | 3,503–3,607 | 1.1 | 12.96 | 16.24 | 21.86 | 0 | 203.9 |
| symfony | 1,749 | 1,689–1,871 | 3.4 | 26.36 | 33.12 | 44.97 | 0 | 228.2 |

### S1 JSON route

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,428 | 5,874–6,465 | 3.5 | 7.38 | 8.35 | 9.89 | 0 | 200.9 |
| plain | 7,039 | 6,589–7,340 | 3.7 | 6.58 | 8.02 | 11.88 | 0 | 185.4 |
| slim | 3,293 | 3,254–3,420 | 1.8 | 14.00 | 17.98 | 27.49 | 0 | 203.9 |
| symfony | 1,525 | 1,210–1,803 | 15.9 | 30.42 | 38.03 | 42.88 | 0 | 228.4 |

### S2 validation (valid POST)

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 5,651 | 5,005–5,964 | 6.5 | 8.11 | 9.89 | 14.91 | 0 | 201.6 |
| plain | 6,664 | 6,208–6,896 | 3.7 | 6.99 | 8.34 | 11.80 | 0 | 187.3 |
| slim | 2,945 | 2,031–3,395 | 19.5 | 15.40 | 22.13 | 29.55 | 0 | 204.5 |
| symfony | 1,659 | 1,405–1,690 | 7.3 | 27.55 | 37.06 | 68.72 | 0 | 229.3 |

### S2i validation (invalid POST → 422)

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 5,937 | 5,698–6,080 | 2.1 | 7.92 | 8.99 | 10.77 | 0 | 202.1 |
| plain | 6,837 | 6,517–7,048 | 2.8 | 6.72 | 8.41 | 11.07 | 0 | 187.7 |
| slim | 3,531 | 3,335–3,657 | 3.2 | 13.10 | 16.18 | 20.02 | 0 | 204.5 |
| symfony | 1,523 | 1,408–1,568 | 3.7 | 29.59 | 40.40 | 62.41 | 0 | 229.3 |

### S3 middleware stack

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,223 | 6,078–6,508 | 2.3 | 7.53 | 8.56 | 10.22 | 0 | 202.1 |
| plain | 6,673 | 6,464–7,387 | 5.0 | 6.50 | 9.06 | 13.23 | 0 | 187.7 |
| slim | 3,486 | 3,360–3,632 | 2.8 | 13.27 | 16.54 | 22.84 | 0 | 204.5 |
| symfony | 1,553 | 1,204–1,681 | 10.7 | 28.80 | 42.71 | 77.01 | 0 | 229.3 |

### S4 DB single query

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 4,723 | 4,362–4,844 | 3.8 | 9.82 | 11.89 | 15.63 | 0 | 209.3 |
| plain | 5,160 | 4,824–5,552 | 5.4 | 9.00 | 12.04 | 16.29 | 0 | 195.6 |
| slim | 2,640 | 2,566–2,787 | 3.2 | 17.45 | 21.77 | 25.94 | 0 | 212.1 |
| symfony | 1,415 | 1,232–1,436 | 5.5 | 32.29 | 41.12 | 52.22 | 0 | 236.8 |

### S5 DB multiple queries (n=10)

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 3,492 | 3,322–3,628 | 3.1 | 13.27 | 16.07 | 21.74 | 0 | 210.5 |
| plain | 4,700 | 4,560–4,978 | 2.9 | 9.50 | 12.89 | 19.79 | 0 | 196.4 |
| slim | 2,485 | 2,325–2,535 | 2.9 | 18.73 | 22.79 | 32.05 | 0 | 212.4 |
| symfony | 1,138 | 1,054–1,332 | 8.0 | 37.58 | 56.39 | 108.23 | 0 | 237.3 |

### S6 DB write/transaction

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 161 | 136–178 | 8.6 | 237.00 | 299.02 | 879.32 | 0 | 210.8 |
| plain | 186 | 170–188 | 4.6 | 233.92 | 259.44 | 833.02 | 0 | 196.4 |
| slim | 145 | 126–169 | 10.5 | 272.67 | 389.41 | 967.05 | 0 | 212.4 |
| symfony | 138 | 116–159 | 11.2 | 282.12 | 460.29 | 836.17 | 0 | 237.6 |

## Caveats

- One laptop-class machine (see Environment); numbers are not portable and include nginx/FPM and loopback costs.
- Governor/turbo were recorded, not pinned; expect run-to-run variance (CV columns) and thermal effects on long runs.
- Fixtures are minimal by design: no auth, no ORM, no extra middleware beyond S3, no TLS. Real apps spend more time in business logic and I/O.
- Symfony DB access uses raw PDO (no Doctrine) to isolate framework overhead; Laravel is not in this report (see `bench/apps/` — Slim + Symfony cover the micro-framework and full-framework points).
- Stride worker mode is reported separately from FPM (see `bench/results/worker-*.md`); numbers here are per-request FPM/`php -S` only.

## How to rerun

```bash
php bench/real.php --apps=stride,plain,slim,symfony --scenarios=S0,S1,S2,S2i,S3,S4,S5,S6 --runs=5 --duration=2s --warmup=2s --connections=50 --threads=4 --runtime=fpm --fpm-workers=8
```

Requirements: `wrk`, plus `nginx` and `php-fpm8.4` for `--runtime=fpm` (or use `--runtime=builtin` for a labelled dev sanity check). Fixture dependencies install automatically when `vendor/` is missing (disable with `--skip-install`).
