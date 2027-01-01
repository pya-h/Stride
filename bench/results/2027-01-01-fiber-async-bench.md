# Stride async I/O concurrency benchmark — 2027-01-01

PHP 8.4.28 (NTS), CPU threads: 8, latency 50 ms, workers 1, pool max 8, duration 2s, warmup 500ms, Swoole 6.3.3.

**Percentiles are per-request latency in milliseconds from curl_multi against a single fixture app; req/s is the median across repeated runs; memory is summed PSS (proportional set size) from /proc/<pid>/smaps_rollup across the server process tree, not summed VmRSS.**

Pooled DB connection budget is `workers * pool-max = 1 * 8 = 8` (database max_connections = 151).

| Engine | Scenario | Concurrency | Requests | req/s | median / p50 ms | p95 ms | p99 ms | Error rate | Peak PSS MiB |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| fpm | sim | 1 | 75 | 18.6 | 51.85 | 64.84 | 65.48 | 0.00% | 28.7 |
| fpm | sim | 16 | 110 | 19.5 | 816.32 | 826.96 | 827.80 | 0.00% | 28.8 |
| fpm | sim | 64 | 206 | 19.6 | 2657.84 | 3270.17 | 3276.23 | 0.00% | 29.3 |
| fpm | db | 1 | 76 | 18.6 | 52.45 | 60.37 | 61.37 | 0.00% | 28.7 |
| fpm | db | 16 | 108 | 19.2 | 833.51 | 842.86 | 843.71 | 0.00% | 28.8 |
| fpm | db | 64 | 204 | 19.2 | 2663.44 | 3339.89 | 3344.25 | 0.00% | 29.3 |
| fpm | redis | 1 | 42 | 10.0 | 100.74 | 110.27 | 110.50 | 0.00% | 28.6 |
| fpm | redis | 16 | 72 | 10.0 | 1604.44 | 1619.27 | 1621.83 | 0.00% | 28.8 |
| fpm | redis | 64 | 168 | 10.0 | 4199.18 | 6436.37 | 6446.17 | 0.00% | 29.2 |
| swoole | sim | 1 | 78 | 19.3 | 50.41 | 59.03 | 59.27 | 0.00% | 18.6 |
| swoole | sim | 16 | 1248 | 305.7 | 50.90 | 60.02 | 62.50 | 0.00% | 20.8 |
| swoole | sim | 64 | 4893 | 1,204.5 | 51.45 | 60.42 | 63.25 | 0.00% | 25.0 |
| swoole | db | 1 | 78 | 19.2 | 50.73 | 59.08 | 59.33 | 0.00% | 18.7 |
| swoole | db | 16 | 656 | 158.6 | 100.80 | 109.71 | 110.35 | 0.00% | 20.9 |
| swoole | db | 64 | 752 | 158.5 | 403.13 | 412.12 | 413.92 | 0.00% | 25.3 |
| swoole | redis | 1 | 41 | 10.0 | 100.92 | 108.77 | 109.93 | 0.00% | 18.7 |
| swoole | redis | 16 | 672 | 160.2 | 100.47 | 109.56 | 109.90 | 0.00% | 20.9 |
| swoole | redis | 64 | 2668 | 635.2 | 100.60 | 110.52 | 113.89 | 0.00% | 25.5 |
| fiber | sim | 1 | 77 | 19.0 | 50.73 | 61.92 | 66.16 | 0.00% | 22.2 |
| fiber | sim | 16 | 1235 | 301.1 | 51.23 | 58.93 | 60.14 | 0.00% | 22.2 |
| fiber | sim | 64 | 4864 | 1,197.2 | 52.17 | 59.95 | 67.15 | 0.00% | 26.7 |
| fiber | db | 1 | 76 | 18.9 | 51.52 | 59.80 | 60.64 | 0.00% | 22.4 |
| fiber | db | 16 | 620 | 147.7 | 107.71 | 115.58 | 117.20 | 0.00% | 24.5 |
| fiber | db | 64 | 725 | 150.1 | 416.90 | 431.52 | 447.38 | 0.00% | 26.9 |
| fiber | redis | 1 | 42 | 10.0 | 100.44 | 109.41 | 110.44 | 0.00% | 22.2 |
| fiber | redis | 16 | 670 | 159.2 | 100.89 | 109.06 | 111.05 | 0.00% | 24.5 |
| fiber | redis | 64 | 2545 | 607.3 | 101.99 | 140.75 | 184.09 | 0.00% | 31.5 |

Runtime verification probes:

- **fpm**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `mysql`
- **swoole**: `isAsync=true`, database `Stride\Async\Db\PooledPdoDatabase`, cache `Stride\Async\Cache\PooledRedisCache`, driver `mysql`
- **fiber**: `isAsync=true`, database `Stride\AsyncFiber\Db\AmpDatabase`, cache `Stride\AsyncFiber\Cache\FiberRedisCache`, driver `mysql`
