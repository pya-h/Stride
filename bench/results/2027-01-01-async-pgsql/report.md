# Stride async I/O concurrency benchmark — 2027-01-01

PHP 8.4.28 (NTS), CPU threads: 8, latency 50 ms, workers 4, pool max 64, duration 2s, warmup 500ms, Swoole 6.3.3.

**Percentiles are per-request latency in milliseconds from curl_multi against a single fixture app; req/s is the median across repeated runs; memory is summed PSS (proportional set size) from /proc/<pid>/smaps_rollup across the server process tree, not summed VmRSS.**

Pooled DB connection budget is `workers * pool-max = 4 * 64 = 256` (database max_connections = 512).

| Engine | Scenario | Concurrency | Requests | req/s | median / p50 ms | p95 ms | p99 ms | Error rate | Peak PSS MiB |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| fpm | db | 1 | 110 | 18.0 | 54.56 | 60.71 | 61.43 | 0.00% | 34.2 |
| fpm | db | 16 | 480 | 72.4 | 219.58 | 228.86 | 231.78 | 0.00% | 34.4 |
| fpm | db | 64 | 624 | 72.7 | 876.43 | 889.92 | 892.96 | 0.00% | 34.8 |
| native | db | 1 | 117 | 19.1 | 50.77 | 60.30 | 60.66 | 0.00% | 27.9 |
| native | db | 16 | 416 | 56.5 | 252.74 | 461.97 | 462.16 | 0.00% | 28.6 |
| native | db | 64 | 568 | 69.0 | 505.59 | 1925.20 | 1925.86 | 0.00% | 29.4 |
| swoole | db | 1 | 117 | 19.1 | 50.81 | 60.25 | 63.70 | 0.00% | 28.4 |
| swoole | db | 16 | 1824 | 303.5 | 51.04 | 60.35 | 61.29 | 0.00% | 36.3 |
| swoole | db | 64 | 7168 | 1,191.2 | 51.45 | 65.10 | 68.53 | 0.00% | 44.4 |

Runtime verification probes:

- **fpm**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `pgsql`
- **native**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `pgsql`
- **swoole**: `isAsync=true`, database `Stride\Async\Db\PooledPdoDatabase`, cache `Stride\Async\Cache\PooledRedisCache`, driver `pgsql`
