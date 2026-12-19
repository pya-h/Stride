# Stride real-HTTP benchmark — 2026-12-15

> **Superseded:** this archived output selected the highest of three sweep medians, which favors high values; its claim that background interference only lowers throughput was wrong. Use [`../2026-12-15-reanalysis.md`](../2026-12-15-reanalysis.md), which reports the median of sweep medians and corrects fixture interpretations. The body below is retained for provenance, not as current benchmark guidance.

**Status:** measured on one machine with the harness in `bench/real.php`. Raw wrk output is in `bench/results/2026-12-15-real/raw/`; the machine-readable summary is `summary.json` next to this report. This file is generated from that JSON — numbers are not hand-copied.

## Methodology

- Workload tool: `wrk` (wrk debian/4.1.0-4+b1 [epoll] Copyright (C) 2012 Will Glozer), 4 threads, 50 connections.
- Per app: endpoint verification over HTTP first (status + decoded JSON + S3 middleware headers), then a 2s warmup on S0, then 5 measured runs of 2s per scenario. Tables show the **median** across runs, with min–max and coefficient of variation (CV) for throughput.
- The whole suite was repeated in 3 sweeps with a rotated app order. The tables report, per app/scenario, the **best sweep median** (background interference only ever lowers throughput, so the best of several sweeps is the closest estimate of the machine's capability). The cross-sweep spread section below shows how far the sweeps disagreed; read ratios within a single sweep table row, not across different sweeps.
- Runtime: nginx + php-fpm (8 static workers, opcache on, JIT off, validate_timestamps=0, no preload). Server: nginx version: nginx/1.30.6; PHP 8.4.28 (fpm-fcgi) (built: Nov 20 2026 13:53:59) (NTS).
- Database: SQLite file (`var/bench.sqlite`, 1,000 seeded rows from `bench/seed-db.php`), reseeded before the DB scenarios and before every S6 run. This isolates framework + PDO/SQLite cost; it is not a network-database result. S6 writes serialize on SQLite's single writer under default journal/synchronous settings, so S6 throughput mostly measures the database, not the framework.
- S7 (streaming/SSE) is omitted from this report: SSE semantics differ per framework and are covered by Stride's streaming example/tests instead.
- PHP opcache (CLI probe): `opcache.enable_cli=0`, `opcache.jit=off`. Under FPM the pool enables opcache with JIT off (see above).

## Environment

| Key | Value |
|---|---|
| Date | 2026-12-15T02:18:27+00:00 |
| Stride commit | `0722722c37f05b62888df1ed9cb9537ee256ac29+dirty` |
| OS / kernel | Linux paya 7.1.5+kali-amd64 #1 SMP PREEMPT_DYNAMIC Kali 7.1.5-1kali1 (2026-07-29) x86_64 |
| CPU | Intel(R) Core(TM) i7-4720HQ CPU @ 2.60GHz (8 logical cores) |
| Governor | schedutil (turbo disabled: no; not changed for this run) |
| PHP | 8.4.28 (cli) |
| Extensions | opcache 8.4.28, PDO 8.4.28, pdo_sqlite 8.4.28 |
| stride | stride/framework repo (0722722), stride/db repo packages/db |
| plain | none plain PHP (no framework) |
| slim | nikic/fast-route 1.4.0, slim/psr7 1.8.2, slim/slim 4.16.1 |
| symfony | symfony/framework-bundle v8.2.1, symfony/http-kernel v8.2.1, symfony/routing v8.2.1 |
| laravel | laravel/framework v12.77.0 |

## Results (best sweep median req/s across runs)

Latency percentiles are wrk's (it emits p50/p75/p90/p99, no p95). `errors` counts socket errors plus non-2xx responses, except S2i where 422 is the expected response. RSS sums per-process VmRSS over the server tree (nginx + php-fpm master/workers, or the `php -S` process) after the scenario runs; shared opcache pages are counted in every worker, so read RSS as relative, not absolute footprint.

### S0 health

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 8,669 | 8,431–8,759 | 1.3 | 5.45 | 6.05 | 6.82 | 0 | 198.5 |
| plain | 11,157 | 11,129–11,459 | 1.1 | 4.23 | 4.72 | 5.38 | 0 | 184.2 |
| slim | 5,538 | 5,350–5,580 | 1.5 | 8.48 | 9.61 | 11.43 | 0 | 203.1 |
| symfony | 2,809 | 2,791–2,850 | 0.8 | 16.77 | 18.70 | 22.14 | 0 | 228.0 |
| laravel | 1,672 | 1,651–1,683 | 0.8 | 28.21 | 31.24 | 34.37 | 0 | 295.6 |

### S1 JSON route

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 8,487 | 8,174–8,567 | 1.6 | 5.55 | 6.24 | 7.20 | 0 | 198.9 |
| plain | 11,168 | 11,130–11,326 | 0.6 | 4.22 | 4.77 | 5.96 | 0 | 183.2 |
| slim | 5,369 | 5,112–5,414 | 2.0 | 8.73 | 10.04 | 11.41 | 0 | 203.2 |
| symfony | 2,666 | 2,657–2,679 | 0.3 | 17.66 | 19.75 | 23.49 | 0 | 228.0 |
| laravel | 1,619 | 1,604–1,633 | 0.6 | 29.12 | 32.16 | 35.64 | 0 | 295.6 |

### S2 validation (valid POST)

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 8,058 | 7,884–8,139 | 1.1 | 5.84 | 6.47 | 7.56 | 0 | 199.9 |
| plain | 10,963 | 10,707–11,010 | 1.0 | 4.29 | 4.95 | 5.81 | 0 | 188.8 |
| slim | 5,222 | 5,160–5,256 | 0.7 | 9.01 | 10.19 | 11.66 | 0 | 203.8 |
| symfony | 2,652 | 2,639–2,665 | 0.4 | 17.81 | 19.91 | 22.90 | 0 | 229.3 |
| laravel | 1,570 | 1,547–1,584 | 0.8 | 29.96 | 33.62 | 37.20 | 0 | 296.6 |

### S2i validation (invalid POST → 422)

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 7,863 | 7,495–7,995 | 2.5 | 5.94 | 6.83 | 7.86 | 0 | 200.7 |
| plain | 10,642 | 9,459–11,302 | 6.9 | 4.34 | 5.19 | 6.63 | 0 | 185.0 |
| slim | 5,223 | 5,008–5,295 | 2.2 | 8.96 | 10.31 | 11.99 | 0 | 203.8 |
| symfony | 2,644 | 2,623–2,661 | 0.6 | 17.82 | 20.02 | 22.44 | 0 | 229.3 |
| laravel | 1,578 | 1,476–1,600 | 2.9 | 29.86 | 33.25 | 36.94 | 0 | 296.6 |

### S3 middleware stack

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 8,416 | 8,050–8,536 | 2.1 | 5.61 | 6.25 | 7.13 | 0 | 200.7 |
| plain | 11,032 | 10,610–11,112 | 1.7 | 4.30 | 4.83 | 5.51 | 0 | 189.2 |
| slim | 5,322 | 5,165–5,357 | 1.3 | 8.80 | 10.02 | 12.18 | 0 | 203.8 |
| symfony | 2,703 | 2,693–2,743 | 0.6 | 17.48 | 19.54 | 22.04 | 0 | 229.3 |
| laravel | 1,592 | 1,579–1,595 | 0.4 | 29.53 | 32.85 | 36.83 | 0 | 296.6 |

### S4 DB single query

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,726 | 6,623–6,793 | 0.9 | 7.03 | 7.77 | 9.06 | 0 | 208.0 |
| plain | 8,641 | 8,558–8,868 | 1.5 | 5.35 | 6.18 | 7.00 | 0 | 197.0 |
| slim | 4,217 | 4,050–4,256 | 1.7 | 11.17 | 12.77 | 14.53 | 0 | 211.3 |
| symfony | 2,310 | 2,197–2,316 | 2.1 | 20.46 | 23.05 | 25.68 | 0 | 236.7 |
| laravel | 1,454 | 1,448–1,463 | 0.4 | 32.27 | 35.98 | 40.22 | 0 | 305.4 |

### S5 DB multiple queries (n=10)

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 4,955 | 4,927–4,989 | 0.5 | 9.45 | 10.70 | 12.15 | 0 | 208.9 |
| plain | 7,617 | 7,438–7,720 | 1.4 | 6.20 | 6.79 | 7.68 | 0 | 197.4 |
| slim | 3,765 | 3,737–3,779 | 0.4 | 12.44 | 14.24 | 16.98 | 0 | 211.6 |
| symfony | 2,205 | 2,187–2,226 | 0.6 | 21.40 | 23.95 | 26.61 | 0 | 237.9 |
| laravel | 1,394 | 1,390–1,401 | 0.3 | 33.66 | 37.16 | 44.33 | 0 | 306.2 |

### S6 DB write/transaction

| App | median req/s | min–max req/s | CV % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 179 | 149–190 | 8.4 | 222.62 | 289.08 | 1,250.00 | 0 | 208.3 |
| plain | 190 | 168–207 | 7.0 | 226.13 | 252.62 | 1,170.00 | 0 | 197.4 |
| slim | 165 | 159–171 | 2.7 | 232.95 | 322.66 | 883.09 | 0 | 211.7 |
| symfony | 164 | 121–168 | 11.4 | 254.18 | 338.27 | 771.43 | 0 | 238.2 |
| laravel | 161 | 137–172 | 8.2 | 244.71 | 345.76 | 1,180.00 | 0 | 310.8 |

## Cross-sweep spread

Each cell is the range of per-sweep medians (lowest–highest) for the same app/scenario. A wide range means the machine was busy during one of the sweeps, not that the framework changed.

| App | S0 | S1 | S2 | S2i | S3 | S4 | S5 | S6 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 7,436–8,669 | 7,442–8,487 | 6,639–8,058 | 6,595–7,863 | 7,192–8,416 | 6,278–6,726 | 4,547–4,955 | 175–179 |
| plain | 10,667–11,157 | 10,587–11,168 | 9,609–10,963 | 9,066–10,642 | 9,026–11,032 | 7,153–8,641 | 6,842–7,617 | 172–190 |
| slim | 4,991–5,538 | 4,970–5,369 | 4,885–5,222 | 4,918–5,223 | 5,214–5,322 | 3,536–4,217 | 3,151–3,765 | 153–165 |
| symfony | 2,199–2,809 | 2,145–2,666 | 2,007–2,652 | 1,977–2,644 | 2,145–2,703 | 1,791–2,310 | 1,714–2,205 | 143–164 |
| laravel | 1,324–1,672 | 1,282–1,619 | 1,413–1,570 | 1,493–1,578 | 1,368–1,592 | 1,259–1,454 | 1,232–1,394 | 139–161 |

## Caveats

- One laptop-class machine (see Environment); numbers are not portable and include nginx/FPM and loopback costs.
- The machine was shared with desktop workloads during some sweeps; see the cross-sweep spread. Absolute req/s from different runs on this machine have varied by up to ~40%, while within-sweep comparisons stayed consistent.
- Governor/turbo were recorded, not pinned; expect run-to-run variance (CV columns) and thermal effects on long runs.
- Fixtures are minimal by design: no auth, no ORM, no extra middleware beyond S3, no TLS. Real apps spend more time in business logic and I/O.
- Symfony and Laravel DB access uses raw PDO (no Doctrine/Eloquent) to isolate framework overhead. Laravel runs with `php artisan optimize` (config/route/event/view caches), matching a production deployment.
- Stride worker mode is reported separately from FPM (see `bench/results/worker-*.md`); numbers here are per-request FPM/`php -S` only.

## How to rerun

```bash
php bench/real.php --apps=stride,plain,slim,symfony,laravel --scenarios=S0,S1,S2,S2i,S3,S4,S5,S6 --runs=5 --duration=2s --warmup=2s --connections=50 --threads=4 --runtime=fpm --fpm-workers=8 --sweeps=3
```

Requirements: `wrk`, plus `nginx` and `php-fpm8.4` for `--runtime=fpm` (or use `--runtime=builtin` for a labelled dev sanity check). Fixture dependencies install automatically when `vendor/` is missing (disable with `--skip-install`).
