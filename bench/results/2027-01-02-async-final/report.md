# Stride async I/O concurrency benchmark — 2027-01-01

PHP 8.4.28 (NTS), CPU threads: 8, latency 50 ms, workers 4, pool max 16, duration 3s, warmup 1s, Swoole 6.3.3.

**Percentiles are per-request latency in milliseconds from curl_multi against a single fixture app; req/s is the median across repeated runs; memory is summed PSS (proportional set size) from /proc/<pid>/smaps_rollup across the server process tree, not summed VmRSS.**

Pooled DB connection budget is `workers * pool-max = 4 * 16 = 64`.

| Engine | Scenario | Concurrency | Requests | req/s | median / p50 ms | p95 ms | p99 ms | Error rate | Peak PSS MiB |
|---|---|---:|---:|---:|---:|---:|---:|---:|---:|
| fpm | sim | 1 | 171 | 18.8 | 51.34 | 61.19 | 62.76 | 0.00% | 32.3 |
| fpm | sim | 16 | 744 | 78.3 | 204.05 | 214.41 | 219.54 | 0.00% | 32.4 |
| fpm | sim | 64 | 888 | 78.3 | 816.43 | 827.19 | 829.62 | 0.00% | 32.8 |
| native | sim | 1 | 174 | 19.1 | 50.39 | 60.69 | 62.13 | 0.00% | 25.6 |
| native | sim | 16 | 612 | 76.5 | 152.28 | 351.49 | 352.57 | 0.00% | 26.1 |
| native | sim | 64 | 818 | 71.4 | 903.10 | 1409.01 | 1409.01 | 0.00% | 27.1 |
| swoole | sim | 1 | 174 | 19.1 | 50.40 | 61.08 | 61.70 | 0.00% | 26.7 |
| swoole | sim | 16 | 2768 | 305.7 | 50.76 | 60.38 | 64.08 | 0.00% | 35.4 |
| swoole | sim | 64 | 10944 | 1,214.0 | 51.18 | 60.59 | 61.78 | 0.00% | 37.5 |

Runtime verification probes:

- **fpm**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `mysql`
- **native**: `isAsync=false`, database `Stride\Db\PdoDatabase`, cache `Stride\Cache\RedisCache`, driver `mysql`
- **swoole**: `isAsync=true`, database `Stride\Async\Db\PooledPdoDatabase`, cache `Stride\Async\Cache\PooledRedisCache`, driver `mysql`
