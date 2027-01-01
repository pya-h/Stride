# Stride real-HTTP benchmark — 2027-01-01

**Status:** measured on one machine with the harness in `bench/real.php`. Raw wrk output is in `bench/results/2027-01-02-final-real/raw/`; the machine-readable summary is `summary.json` next to this report. This file is generated from that JSON — numbers are not hand-copied.

## Methodology

- Workload tool: `wrk` (wrk debian/4.1.0-4+b1 [epoll] Copyright (C) 2012 Will Glozer), 4 threads, 50 connections.
- Per app: endpoint verification over HTTP first (status + decoded JSON + S3 middleware headers), then a 1s warmup on S0, then 3 measured runs of 1s per scenario. Within each sweep, throughput and latency are medians across runs.
- The whole suite was repeated in 3 sweeps with a rotated app order. Reported throughput and latency are the median of the per-sweep medians; ranges and CV are computed across sweep medians. These ranges describe observed spread and are not confidence intervals.
- Runtime: nginx + php-fpm (8 static workers, opcache on, JIT off, validate_timestamps=0, no preload). Server: nginx version: nginx/1.30.6; PHP 8.4.28 (fpm-fcgi) (built: Nov 20 2026 13:53:59) (NTS).
- Database: SQLite file (`var/bench.sqlite`, 1,000 seeded rows from `bench/seed-db.php`), reseeded before the DB scenarios and before every S6 run. This isolates framework + PDO/SQLite cost; it is not a network-database result. S6 writes serialize on SQLite's single writer under default journal/synchronous settings, so S6 throughput mostly measures the database, not the framework.
- S7 (streaming/SSE) is omitted from this report: SSE semantics differ per framework and are covered by Stride's streaming example/tests instead.
- PHP opcache (CLI probe): `opcache.enable_cli=0`, `opcache.jit=off`. Under FPM the pool enables opcache with JIT off (see above).

## Environment

| Key | Value |
|---|---|
| Date | 2027-01-01T20:41:49+00:00 |
| Stride commit | `4f1cefe8b255cc393262300b9fdbbf6303583677+dirty` |
| Source status | `3 changed path(s); see summary.json` |
| OS / kernel | Linux paya 7.1.5+kali-amd64 #1 SMP PREEMPT_DYNAMIC Kali 7.1.5-1kali1 (2026-07-29) x86_64 |
| CPU | Intel(R) Core(TM) i7-4720HQ CPU @ 2.60GHz (8 logical cores) |
| Governor | schedutil (turbo disabled: no; not changed for this run) |
| PHP | 8.4.28 (cli) |
| Extensions | opcache 8.4.28, PDO 8.4.28, pdo_sqlite 8.4.28 |
| stride | stride/framework repo (4f1cefe), stride/db repo packages/db |
| plain | none plain PHP (no framework) |
| slim | nikic/fast-route 1.4.0, slim/psr7 1.8.2, slim/slim 4.16.1 |
| symfony | symfony/framework-bundle v8.2.1, symfony/http-kernel v8.2.1, symfony/routing v8.2.1 |
| laravel | laravel/framework v12.77.0 |

## Results (median of per-sweep medians, req/s)

Latency percentiles are wrk's (it emits p50/p75/p90/p99, no p95). `errors` counts socket errors plus non-2xx responses, except S2i where 422 is the expected response. RSS sums per-process VmRSS over the server tree (nginx + php-fpm master/workers, or the `php -S` process) after the scenario runs; shared opcache pages are counted in every worker, so read RSS as relative, not absolute footprint.

### S0 health

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,574 | 6,460–6,610 | 1.0 | 7.09 | 8.03 | 9.22 | 0 | 248.6 |
| plain | 8,577 | 7,906–8,922 | 5.0 | 5.12 | 6.79 | 8.38 | 0 | 236.0 |
| slim | 4,128 | 4,092–4,219 | 1.3 | 11.12 | 13.01 | 15.34 | 0 | 254.2 |
| symfony | 2,118 | 1,944–2,262 | 6.2 | 22.07 | 25.58 | 29.11 | 0 | 275.8 |
| laravel | 1,096 | 1,069–1,236 | 6.5 | 40.24 | 49.43 | 56.60 | 0 | 350.5 |

### S1 JSON route

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,466 | 6,332–6,921 | 3.8 | 7.32 | 8.09 | 9.38 | 0 | 248.9 |
| plain | 8,701 | 8,349–9,432 | 5.1 | 5.34 | 6.32 | 7.92 | 0 | 237.5 |
| slim | 4,206 | 4,157–4,253 | 0.9 | 11.00 | 12.82 | 15.40 | 0 | 254.2 |
| symfony | 1,999 | 1,997–2,088 | 2.1 | 22.89 | 26.92 | 30.34 | 0 | 275.9 |
| laravel | 1,155 | 1,147–1,231 | 3.2 | 39.58 | 45.62 | 54.29 | 0 | 350.6 |

### S2 validation (valid POST)

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,305 | 6,061–6,419 | 2.4 | 7.56 | 8.43 | 10.60 | 0 | 251.1 |
| plain | 8,176 | 8,128–8,919 | 4.3 | 5.60 | 6.59 | 7.87 | 0 | 241.0 |
| slim | 3,905 | 3,800–4,052 | 2.6 | 11.78 | 14.53 | 17.42 | 0 | 255.9 |
| symfony | 2,003 | 2,002–2,103 | 2.3 | 23.05 | 26.54 | 30.44 | 0 | 278.2 |
| laravel | 1,132 | 1,080–1,203 | 4.4 | 40.71 | 45.63 | 53.20 | 0 | 352.4 |

### S2i validation (invalid POST → 422)

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,189 | 6,052–6,347 | 1.9 | 7.64 | 8.53 | 9.79 | 48 | 251.7 |
| plain | 8,488 | 7,885–8,744 | 4.3 | 5.43 | 6.33 | 7.58 | 0 | 241.4 |
| slim | 4,003 | 3,936–4,031 | 1.0 | 11.52 | 13.84 | 16.88 | 48 | 255.9 |
| symfony | 2,008 | 1,965–2,119 | 3.2 | 23.16 | 26.68 | 32.42 | 0 | 278.2 |
| laravel | 1,129 | 1,124–1,201 | 3.0 | 40.94 | 46.06 | 53.77 | 0 | 352.4 |

### S3 response/middleware semantics (non-equivalent fixtures)

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,290 | 6,271–7,010 | 5.3 | 7.37 | 8.30 | 9.25 | 0 | 251.8 |
| plain | 8,786 | 8,441–8,999 | 2.6 | 5.31 | 6.22 | 6.93 | 0 | 241.4 |
| slim | 4,159 | 4,099–4,257 | 1.6 | 11.23 | 13.25 | 15.48 | 0 | 255.9 |
| symfony | 2,105 | 2,052–2,132 | 1.6 | 22.31 | 25.21 | 29.47 | 0 | 278.2 |
| laravel | 1,154 | 1,141–1,170 | 1.0 | 40.03 | 45.51 | 52.16 | 0 | 352.4 |

### S4 DB single query

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 4,888 | 4,866–5,463 | 5.4 | 9.43 | 11.25 | 13.78 | 0 | 258.9 |
| plain | 6,789 | 6,567–6,825 | 1.7 | 6.90 | 7.73 | 9.72 | 0 | 248.6 |
| slim | 3,220 | 3,199–3,237 | 0.5 | 14.48 | 17.13 | 19.96 | 0 | 263.0 |
| symfony | 1,676 | 1,672–1,686 | 0.4 | 27.05 | 32.53 | 39.39 | 0 | 285.2 |
| laravel | 1,028 | 1,014–1,092 | 3.3 | 44.15 | 50.80 | 58.08 | 0 | 359.5 |

### S5 DB multiple queries (n=10)

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 4,175 | 4,160–4,485 | 3.5 | 11.13 | 13.02 | 15.01 | 0 | 259.4 |
| plain | 5,909 | 5,456–5,947 | 3.9 | 7.80 | 9.10 | 11.23 | 0 | 249.6 |
| slim | 2,843 | 2,796–2,857 | 0.9 | 16.28 | 19.75 | 22.58 | 0 | 263.0 |
| symfony | 1,703 | 1,378–1,735 | 10.1 | 27.38 | 31.21 | 35.52 | 0 | 286.0 |
| laravel | 1,006 | 982–1,043 | 2.5 | 46.40 | 51.25 | 57.79 | 0 | 359.9 |

### S6 DB write/transaction

| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 170 | 126–182 | 15.2 | 237.21 | 253.81 | 738.83 | 0 | 259.4 |
| plain | 166 | 156–179 | 5.8 | 248.30 | 287.71 | 493.85 | 0 | 249.7 |
| slim | 128 | 124–154 | 9.8 | 275.52 | 401.00 | 568.97 | 0 | 263.0 |
| symfony | 125 | 120–147 | 8.9 | 287.28 | 380.23 | 660.86 | 0 | 286.0 |
| laravel | 153 | 153–170 | 5.1 | 248.11 | 327.45 | 639.80 | 0 | 359.9 |

## Cross-sweep spread

Each cell is the range of per-sweep medians (lowest–highest) for the same app/scenario. It is descriptive spread from the sweep blocks, not a confidence interval or proof that background load only moved results downward.

| App | S0 | S1 | S2 | S2i | S3 | S4 | S5 | S6 |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| stride | 6,460–6,610 | 6,332–6,921 | 6,061–6,419 | 6,052–6,347 | 6,271–7,010 | 4,866–5,463 | 4,160–4,485 | 126–182 |
| plain | 7,906–8,922 | 8,349–9,432 | 8,128–8,919 | 7,885–8,744 | 8,441–8,999 | 6,567–6,825 | 5,456–5,947 | 156–179 |
| slim | 4,092–4,219 | 4,157–4,253 | 3,800–4,052 | 3,936–4,031 | 4,099–4,257 | 3,199–3,237 | 2,796–2,857 | 124–154 |
| symfony | 1,944–2,262 | 1,997–2,088 | 2,002–2,103 | 1,965–2,119 | 2,052–2,132 | 1,672–1,686 | 1,378–1,735 | 120–147 |
| laravel | 1,069–1,236 | 1,147–1,231 | 1,080–1,203 | 1,124–1,201 | 1,141–1,170 | 1,014–1,092 | 982–1,043 | 153–170 |

## Caveats

- One laptop-class machine (see Environment); numbers are not portable and include nginx/FPM and loopback costs.
- The machine was shared with desktop workloads during some sweeps; interference can raise or lower an observed sample. Use the sweep ranges to judge stability, and do not treat sweep blocks as a confidence interval.
- Governor/turbo were recorded, not pinned; expect run-to-run variance (CV columns) and thermal effects on long runs.
- Fixtures are minimal by design: no auth, no ORM, no additional middleware beyond the S3 scenario, no TLS. S3 does not have equivalent middleware implementations across fixtures. Real apps spend more time in business logic and I/O.
- Symfony and Laravel DB access uses raw PDO (no Doctrine/Eloquent) to isolate framework overhead. Laravel runs with `php artisan optimize` (config/route/event/view caches), matching a production deployment.
- Stride worker mode is reported separately from FPM (see `bench/results/worker-*.md`); numbers here are per-request FPM/`php -S` only.

## How to rerun

```bash
php bench/real.php --apps=stride,plain,slim,symfony,laravel --scenarios=S0,S1,S2,S2i,S3,S4,S5,S6 --runs=3 --duration=1s --warmup=1s --connections=50 --threads=4 --runtime=fpm --fpm-workers=8 --sweeps=3
```

Requirements: `wrk`, plus `nginx` and `php-fpm8.4` for `--runtime=fpm` (or use `--runtime=builtin` for a labelled dev sanity check). Fixture dependencies install automatically when `vendor/` is missing (disable with `--skip-install`).
