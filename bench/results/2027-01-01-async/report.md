# Stride async I/O concurrency benchmark — 2027-01-01

PHP 8.4.28 (NTS), CPU threads: 8, latency 50 ms, workers 4, pool max 64, duration 2s, warmup 500ms, Swoole 6.3.3.

**Percentiles are per-request latency in milliseconds from curl_multi against a single fixture app; req/s is the median across repeated runs; memory is summed PSS (proportional set size) from /proc/<pid>/smaps_rollup across the server process tree, not summed VmRSS.**

Pooled DB connection budget is `workers * pool-max = 4 * 64 = 256` (database max_connections = 512).

| Engine | Scenario | Concurrency | Requests | req/s | median / p50 ms | p95 ms | p99 ms | Error rate | Peak PSS MiB |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| fpm | sim | 1 | 114 | 18.9 | 51.28 | 60.74 | 62.08 | 0.00% | 32.3 |
| fpm | sim | 16 | 516 | 78.5 | 203.51 | 212.18 | 218.55 | 0.00% | 32.4 |
| fpm | sim | 64 | 660 | 78.2 | 814.38 | 823.56 | 825.93 | 0.00% | 32.9 |
| fpm | db | 1 | 114 | 18.7 | 51.89 | 60.50 | 61.49 | 0.00% | 32.0 |
| fpm | db | 16 | 504 | 77.6 | 206.03 | 215.49 | 215.96 | 0.00% | 32.1 |
| fpm | db | 64 | 648 | 77.5 | 822.73 | 832.10 | 835.35 | 0.00% | 32.6 |
| fpm | redis | 1 | 111 | 18.2 | 54.08 | 61.43 | 61.69 | 0.00% | 31.8 |
| fpm | redis | 16 | 492 | 74.7 | 213.17 | 221.21 | 225.13 | 0.00% | 32.0 |
| fpm | redis | 64 | 636 | 74.7 | 852.50 | 861.29 | 864.34 | 0.00% | 32.5 |
| native | sim | 1 | 117 | 19.2 | 50.38 | 59.52 | 63.90 | 0.00% | 26.0 |
| native | sim | 16 | 300 | 38.5 | 451.59 | 452.75 | 452.75 | 0.00% | 26.4 |
| native | sim | 64 | 596 | 68.9 | 1204.27 | 1358.03 | 1358.05 | 0.00% | 27.2 |
| native | db | 1 | 117 | 19.2 | 50.54 | 59.47 | 60.47 | 0.00% | 26.2 |
| native | db | 16 | 414 | 72.5 | 201.25 | 403.88 | 403.88 | 0.00% | 26.5 |
| native | db | 64 | 594 | 66.8 | 758.47 | 1413.05 | 1413.06 | 0.00% | 27.4 |
| native | redis | 1 | 111 | 18.4 | 53.54 | 58.88 | 60.03 | 0.00% | 26.0 |
| native | redis | 16 | 451 | 71.7 | 167.62 | 321.10 | 322.45 | 0.00% | 26.3 |
| native | redis | 64 | 544 | 66.0 | 854.08 | 1173.43 | 1173.44 | 0.00% | 27.1 |
| swoole | sim | 1 | 117 | 19.2 | 50.39 | 59.92 | 60.43 | 0.00% | 27.5 |
| swoole | sim | 16 | 1872 | 307.3 | 50.74 | 59.45 | 60.67 | 0.00% | 33.6 |
| swoole | sim | 64 | 7488 | 1,221.4 | 51.15 | 58.39 | 60.47 | 0.00% | 42.5 |
| swoole | db | 1 | 117 | 19.2 | 50.59 | 59.63 | 59.71 | 0.00% | 27.7 |
| swoole | db | 16 | 1872 | 304.9 | 50.79 | 59.60 | 62.42 | 0.00% | 36.2 |
| swoole | db | 64 | 7296 | 1,207.1 | 51.15 | 60.83 | 65.11 | 0.00% | 53.6 |
| swoole | redis | 1 | 111 | 18.4 | 53.30 | 59.22 | 59.84 | 0.00% | 27.1 |
| swoole | redis | 16 | 1776 | 292.0 | 53.58 | 60.17 | 61.03 | 0.00% | 34.2 |
| swoole | redis | 64 | 6957 | 1,143.5 | 54.74 | 63.16 | 64.50 | 0.00% | 42.9 |

Runtime verification probes:

- **fpm**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `mysql`
- **native**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `mysql`
- **swoole**: `isAsync=true`, database `Stride\Async\Db\PooledPdoDatabase`, cache `Stride\Async\Cache\PooledRedisCache`, driver `mysql`
